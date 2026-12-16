<?php

namespace App\Livewire;

use App\Helpers\DeviceDetector;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;

class ExamLogin extends Component
{
    public $studentId;

    public $examPassword;

    public $deviceConflict = false;

    public $showPassword = false;

    public function toggleShowPassword()
    {
        $this->showPassword = ! $this->showPassword;
    }

    public function mount()
    {
        // check environment set values for local
        if (env('APP_ENV') == 'local') {
            // $this->studentId = "PNMTC/DA/RGN/24/25/001";
            $this->examPassword = 'vaQTusuK';
        }
    }

    public function render()
    {
        return view('livewire.exam-login');
    }

    /**
     * Generate a unique device identifier
     */
    private function getDeviceInfo()
    {
        $detector = new DeviceDetector;

        return json_encode($detector->getDeviceInfo());
    }

    public function startExam()
    {
        $this->validate([
            'studentId' => 'required',
            'examPassword' => 'required',
        ]);

        $student = Student::where('student_id', $this->studentId)->first();

        if (! $student) {
            session()->flash('error', 'Invalid Student ID');

            return;
        }

        $exam = Exam::where('password', $this->examPassword)->first();

        if (! $exam) {
            session()->flash('error', 'Invalid Exam Password');

            return;
        }

        // Sync exam schedule status immediately upon lookup
        $exam->syncScheduleStatus();

        if (! app(\App\Services\Exams\RegisteredExamDeviceService::class)->allows($exam, request())) {
            session()->flash('error', 'This examination is restricted to approved institutional devices. Please use a registered device or contact the examination office.');

            return;
        }

        // Hard cut-off: prevent login outside of exam availability period or if completed
        if ($exam->status === 'completed' || ($exam->end_date && now()->isAfter($exam->end_date))) {
            // A closed examination may only be reconciled by a candidate with
            // an existing attempt; never create a new session or show its paper.
            $user = User::where('email', $student->email)->first();
            $existing = $user ? ExamSession::where('exam_id', $exam->id)->where('student_id', $user->id)->first() : null;
            if ($existing && $this->canReconcile($existing)) {
                return $this->openRecovery($existing, $student);
            }
            session()->flash('error', 'The scheduled time for this examination has ended.');
            return;
        }

        if ($exam->start_date && now()->isBefore($exam->start_date)) {
            session()->flash('error', 'This examination has not started yet.');

            return;
        }

       // Additional validation: Check if the student is eligible to take the exam
       // TEMPORARILY DISABLED - allowing all students to login
       /*
        if (!$student->isEligibleForExam($exam) && config('app.name') == 'MHTIA CIS') {
            session()->flash('error', "
            Dear " . $student->first_name . ",
            You are not eligible to take this exam. You have pending fees to clear. Please see the accounts Office for clearance.");
            return;
        }
        */

        // Create or find User for Student
        try {
            // Check if Student has user account, else create one
            $user = User::where('email', $student->email)->first();

            if (! $user) {
                $student->createUser();
                $user = User::where('email', $student->email)->first();
            }

            if (! $user) {
                Log::error('Failed to create or find user for student', [
                    'student_id' => $student->student_id,
                    'email' => $student->email,
                ]);
                session()->flash('error', 'System error: Unable to initialize exam session. Please contact support.');

                return;
            }

            // Generate a unique session token for this device access
            $sessionToken = Str::random(40);
            $deviceInfo = $this->getDeviceInfo();

            // Check if there's an existing active exam session
            $existingSession = ExamSession::where('exam_id', $exam->id)
                ->where('student_id', $user->id)
                ->first();

            if ($existingSession) {
                if ($this->canReconcile($existingSession)) {
                    return $this->openRecovery($existingSession, $student);
                }
                // Check if this session is being accessed from another device
                if ($existingSession->isBeingAccessedFromDifferentDevice($sessionToken, $deviceInfo)) {
                    Log::warning('Attempt to access exam from multiple devices detected', [
                        'session_id' => $existingSession->id,
                        'student_id' => $student->student_id,
                        'current_device' => $deviceInfo,
                        'saved_device' => $existingSession->device_info,
                    ]);

                    $this->deviceConflict = true;
                    session()->flash('error', 'This exam is already in progress on another device. You can only access the exam from one device at a time.');

                    return;
                }

                // Check if the session has a completed_at date in the future (restored session)
                if ($existingSession->completed_at && $existingSession->completed_at->isFuture()) {
                    Log::info('Restored exam session detected', [
                        'session_id' => $existingSession->id,
                        'student_id' => $student->student_id,
                        'completed_at' => $existingSession->completed_at->toDateTimeString(),
                        'extra_time_minutes' => $existingSession->extra_time_minutes,
                    ]);

                    // Update device access info for this restored session
                    $existingSession->updateDeviceAccess($sessionToken, $deviceInfo);
                }
                // If the adjusted completion time is in the past, the session has expired
                elseif ($existingSession->adjustedCompletionTime?->isPast()) {
                    Log::info('Existing session found but expired', [
                        'session_id' => $existingSession->id,
                        'student_id' => $student->student_id,
                        'expired_at' => $existingSession->adjustedCompletionTime,
                    ]);

                    // The server scheduler finalizes expired sessions under a
                    // row lock and calculates the score. Never mark completion
                    // here without scoring the persisted responses.
                    $existingSession->updateDeviceAccess($sessionToken, $deviceInfo);
                } else {
                    // Update device access info for this session
                    $existingSession->updateDeviceAccess($sessionToken, $deviceInfo);
                }
            }

            // Scope browser authorization to this candidate and examination.
            session()->regenerate();
            session([
                'exam_session_token' => $sessionToken,
                \App\Services\Exams\ExamBrowserAccess::GRANT => [
                    'exam_id' => (int) $exam->id,
                    'student_id' => (int) $student->id,
                    'user_id' => (int) $user->id,
                ],
            ]);

            return redirect()->route('exams', [
                'slug' => $exam->slug,
                'student_id' => $student->id,
            ]);
        } catch (\Throwable $th) {
            Log::error('Error in startExam', [
                'error' => $th->getMessage(),
                'student_id' => $student->student_id ?? null,
                'exam_id' => $exam->id ?? null,
            ]);

            session()->flash('error', 'An error occurred. Please try again or contact support.');
        }
    }

    private function canReconcile(ExamSession $session): bool
    {
        return $session->started_at && ($session->completed_at?->lte(now()) || $session->adjusted_completion_time?->lte(now()))
            && ! DB::table('exam_session_resume_requests')->where('exam_session_id', $session->id)->whereNull('activated_at')->exists();
    }

    private function openRecovery(ExamSession $session, Student $student)
    {
        $token = Str::random(40);
        DB::transaction(function () use ($session, $token) {
            $locked = ExamSession::query()->lockForUpdate()->findOrFail($session->id);
            abort_unless($this->canReconcile($locked), 409);
            $locked->updateDeviceAccess($token, $this->getDeviceInfo());
        }, 3);
        session()->regenerate();
        session([
            'exam_session_token' => $token,
            \App\Services\Exams\ExamBrowserAccess::GRANT => [
                'exam_id' => (int) $session->exam_id, 'student_id' => (int) $student->id,
                'user_id' => (int) $session->student_id, 'recovery_only' => true,
            ],
        ]);
        return redirect()->route('exam-sessions.recovery', ['session' => $session->id]);
    }
}
