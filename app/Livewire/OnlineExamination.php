<?php

namespace App\Livewire;

use App\Helpers\DeviceDetector;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Response;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Component;

class OnlineExamination extends Component
{
    public $examPassword = '';

    public $student_id = null;

    public $exam;

    public $questions = [];

    public $responses = [];

    public $flaggedQuestions = []; // Array of flagged question IDs

    public $remainingTime;

    public $examStartTime;

    public $examSession;

    public $student_name;

    public $hours;

    public $minutes;

    public $seconds;

    public $user;

    public $student;

    public $student_index;

    public $startedAt;

    public $estimatedEndTime;

    public $deviceConflict = false;

    public $readOnlyMode = false; // New property for read-only access to completed exams

    public $timerStart;

    public $timerFinish;

    public $examExpired = false;

    public $timeExpiredAt = null;

    public $serverTime; // For ExamClock sync

    // Themeing support and one-by-one navigation
    public string $theme = 'default';

    public int $currentIndex = 0;

    // Add examTimeExpired to listeners for new timer component
    protected $listeners = ['submitExam', 'examTimeExpired', 'heartbeat'];

    // Update the mount method to properly handle restored exam sessions
    public function mount($examPassword, $student_id = null)
    {
        $this->examPassword = $examPassword;
        $this->student_id = $student_id;

        $student = Student::find($student_id);
        if (! $student) {
            abort(404, 'Student not found');
        }

        $this->student_name = $student->first_name.' '.$student->last_name.' '.$student->other_name;
        $this->student = $student; // Save student instance for reuse
        $this->exam = Exam::with('course')->where('password', $this->examPassword)->first();

        if (! $this->exam) {
            abort(404, 'Exam not found');
        }

        if (! app(\App\Services\Exams\RegisteredExamDeviceService::class)->allows($this->exam, request())) {
            abort(403, 'This examination is restricted to approved institutional devices.');
        }

        // Hard cut-off: prevent access outside of exam availability period
        if ($this->exam->end_date && now()->isAfter($this->exam->end_date)) {
            session()->flash('error', 'The scheduled time for this examination has ended.');
            return redirect()->route('take-exam');
        }

        if ($this->exam->start_date && now()->isBefore($this->exam->start_date)) {
            session()->flash('error', 'This examination has not started yet.');
            return redirect()->route('take-exam');
        }

        // Initialize user and session
        $this->initializeExamSession();

        // Load active exam theme from settings (fallback to default)
        try {
            $activeTheme = \Illuminate\Support\Facades\DB::table('settings')
                ->where('key', 'exam_active_theme')
                ->value('value');
            if (in_array($activeTheme, ['default', 'one-by-one'])) {
                $this->theme = $activeTheme;
            }
        } catch (\Throwable $e) {
            // If settings table doesn't exist yet or any error occurs, keep default theme
            Log::warning('Exam theme read failed, using default', ['error' => $e->getMessage()]);
            $this->theme = 'default';
        }

        // Check if exam is completed - but account for restored sessions
        if ($this->examSession && $this->examSession->completed_at) {
            // A restored session has completed_at set to a future date with auto_submitted set to false
            $isRestoredSession = $this->examSession->completed_at->isFuture() && ! $this->examSession->auto_submitted;

            // Only set read-only mode if it's NOT a restored session
            $this->readOnlyMode = ! $isRestoredSession;

            // Log the session status for debugging
            Log::info('Exam session status determined', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'completed_at' => $this->examSession->completed_at->toDateTimeString(),
                'is_future_date' => $this->examSession->completed_at->isFuture(),
                'auto_submitted' => $this->examSession->auto_submitted,
                'is_restored_session' => $isRestoredSession,
                'read_only_mode' => $this->readOnlyMode,
            ]);
        }

        // Load existing responses from the database
        $this->loadResponses();

        // Then load questions with the loaded responses
        $this->loadQuestions();
    }

    /**
     * Generate a unique device identifier
     */
    private function getDeviceInfo()
    {
        $detector = new DeviceDetector;

        return json_encode($detector->getDeviceInfo());
    }

    private function ensureRegisteredDeviceAccess(): void
    {
        if (! app(\App\Services\Exams\RegisteredExamDeviceService::class)->allows($this->exam, request())) {
            abort(403, 'This examination is restricted to approved institutional devices.');
        }
    }

    /**
     * Handle regular heartbeat from client to update last activity
     */
    public function heartbeat()
    {
        $this->ensureRegisteredDeviceAccess();

        if ($this->examSession) {
            $sessionToken = session('exam_session_token');
            if ($sessionToken) {
                $this->examSession->last_activity = now();
                $this->examSession->save();
            }
        }
    }

    protected function loadResponses()
    {
        // Check device consistency before loading responses
        if (! $this->validateDeviceAccess()) {
            return;
        }

        $existingResponses = Response::where('exam_session_id', $this->examSession->id)->get();

        // Map responses to question IDs for easier access
        $this->responses = $existingResponses->mapWithKeys(function ($response) {
            return [$response->question_id => $response->selected_option];
        })->toArray();

        // Store in session as backup
        session()->put('responses', $this->responses);
    }

    /**
     * Validate that the current device matches the session device
     */
    public function validateDeviceAccess()
    {
        // Get the current device info and token
        $currentDeviceInfo = $this->getDeviceInfo();
        $sessionToken = session('exam_session_token');

        // If no token in session, generate a new one
        if (! $sessionToken) {
            $sessionToken = Str::random(40);
            session(['exam_session_token' => $sessionToken]);
        }

        // If the exam is completed (in read-only mode), we're less strict about device validation
        if ($this->readOnlyMode) {
            // Still update the device info for tracking purposes, but don't enforce restrictions
            $this->examSession->updateDeviceAccess($sessionToken, $currentDeviceInfo);

            Log::info('Device access allowed in read-only mode', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'device_info' => $currentDeviceInfo,
            ]);

            return true;
        }

        // If the session is being accessed from a different device
        if ($this->examSession->isBeingAccessedFromDifferentDevice($sessionToken, $currentDeviceInfo)) {
            $this->deviceConflict = true;

            Log::warning('Device conflict detected during exam', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'saved_device' => $this->examSession->device_info,
                'current_device' => $currentDeviceInfo,
            ]);

            return false;
        }

        // Keep updating the last activity time
        $this->examSession->updateDeviceAccess($sessionToken, $currentDeviceInfo);

        return true;
    }

    public function initializeExamSession()
    {
        try {
            // Use existing or create a new user
            $this->user = User::firstOrCreate(
                ['email' => $this->student->email],
                ['name' => $this->student_name]
            );

            $this->student_index = $this->student->student_id;

            // Serialize the first login for this user so concurrent V1 requests
            // cannot create separate examination sessions.
            $existingSession = null;
            \Illuminate\Support\Facades\DB::transaction(function () use (&$existingSession) {
                User::query()->whereKey($this->user->id)->lockForUpdate()->firstOrFail();
                $existingSession = ExamSession::where('exam_id', $this->exam->id)
                    ->where('student_id', $this->user->id)
                    ->first();

                if (! $existingSession) {
                    $now = now();
                    $token = session('exam_session_token') ?? Str::random(40);
                    session(['exam_session_token' => $token]);
                    $this->examSession = ExamSession::create([
                        'exam_id' => $this->exam->id,
                        'student_id' => $this->user->id,
                        'started_at' => $now,
                        'completed_at' => null,
                        'extra_time_minutes' => 0,
                        'extra_time_added_at' => null,
                        'auto_submitted' => false,
                        'session_token' => $token,
                        'device_info' => $this->getDeviceInfo(),
                        'last_activity' => $now,
                    ]);
                    app(\App\Services\Exams\SessionQuestionAssignment::class)->ensure($this->examSession);
                }
            }, 3);

            if ($existingSession) {
                // Use the existing session. An approved restoration begins at
                // the candidate's real exam entry, not at the admin's action.
                $this->examSession = $existingSession;
                $sessionToken = session('exam_session_token') ?? Str::random(40);
                session(['exam_session_token' => $sessionToken]);
                $deviceInfo = $this->getDeviceInfo();
                if (! $this->examSession->isBeingAccessedFromDifferentDevice($sessionToken, $deviceInfo)
                    || $this->examSession->device_mismatch_bypassed) {
                    app(\App\Services\Exams\DeferredExamSessionRestoration::class)
                        ->activate($this->examSession->id, $this->user->id);
                    $this->examSession->refresh();
                }

                Log::info('Using existing exam session', [
                    'session_id' => $this->examSession->id,
                    'student_id' => $this->student->student_id,
                    'start_time' => $this->examSession->started_at->toDateTimeString(),
                    'end_time' => $this->examSession->completed_at ? $this->examSession->completed_at->toDateTimeString() : 'Not completed',
                ]);

                // Validate device access
                if (! $this->validateDeviceAccess()) {
                    return;
                }
            } else {
                // The session and complete paper were committed atomically above.
                Log::info('New exam session created', [
                    'session_id' => $this->examSession->id,
                    'student_id' => $this->student->student_id,
                    'exam_start' => $this->examSession->started_at?->toDateTimeString(),
                ]);
            }

            // Calculate exam end time including any extra time
            $examDuration = (int) $this->exam->duration;
            $extraTime = (int) $this->examSession->extra_time_minutes;
            $totalDuration = $examDuration + $extraTime;

            $this->examStartTime = Carbon::parse($this->examSession->started_at);
            $this->remainingTime = $this->calculateRemainingTime();

            // Pass current server time for ExamClock synchronization
            $this->serverTime = now();

            // If extra time has been added, log it for monitoring
            if ($extraTime > 0) {
                Log::info('Extra time applied to exam session', [
                    'session_id' => $this->examSession->id,
                    'extra_time' => $extraTime,
                    'total_duration' => $totalDuration,
                ]);
            }

        } catch (\Exception $e) {
            Log::error('Error initializing exam session', [
                'error' => $e->getMessage(),
                'student_id' => $this->student->student_id ?? null,
                'exam_id' => $this->exam->id ?? null,
            ]);

            abort(500, 'An error occurred while setting up the exam session.');
        }
    }

    // public function loadQuestions()
    // {
    //     try {
    //         // Get the number of questions per session from the exam configuration or use 140 as fallback
    //         $questionsPerSession = $this->exam->questions_per_session ?? 140;

    //         // First, get any questions that the student has already answered
    //         $answeredQuestionIds = array_keys($this->responses);
    //         $answeredQuestions = [];

    //         if (!empty($answeredQuestionIds)) {
    //             $answeredQuestions = $this->exam->questions()
    //                 ->whereIn('id', $answeredQuestionIds)
    //                 ->get();

    //             Log::info('Prioritizing previously answered questions', [
    //                 'session_id' => $this->examSession->id,
    //                 'student_id' => $this->student->student_id,
    //                 'answered_count' => count($answeredQuestions)
    //             ]);
    //         }

    //         // Calculate how many additional random questions we need
    //         $additionalQuestionsNeeded = $questionsPerSession - count($answeredQuestions);

    //         // If we need additional questions, get them randomly but exclude already answered ones
    //         $randomQuestions = collect([]);
    //         if ($additionalQuestionsNeeded > 0) {
    //             $randomQuestions = $this->exam->questions()
    //                 ->when(!empty($answeredQuestionIds), function($query) use ($answeredQuestionIds) {
    //                     return $query->whereNotIn('id', $answeredQuestionIds);
    //                 })
    //                 ->inRandomOrder()
    //                 ->take($additionalQuestionsNeeded)
    //                 ->get();
    //         }

    //         // Merge the answered questions with the random questions
    //         $examQuestions = $answeredQuestions->merge($randomQuestions);

    //         // Log question selection details for debugging
    //         Log::info('Exam questions loaded', [
    //             'session_id' => $this->examSession->id,
    //             'total_questions' => $examQuestions->count(),
    //             'previously_answered' => count($answeredQuestions),
    //             'random_questions' => $randomQuestions->count()
    //         ]);

    //         // Map the questions to the format expected by the view
    //         $this->questions = $examQuestions->map(function ($question) {
    //             // Get the response for this question if it exists
    //             $response = Response::where('exam_session_id', $this->examSession->id)
    //                 ->where('question_id', $question->id)
    //                 ->first();

    //             // Update the responses array with the selected option
    //             $this->responses[$question->id] = $response ? $response->selected_option : null;

    //             return [
    //                 'id' => $question->id,
    //                 'question' => $question->question_text,
    //                 'options' => $question->options->toArray(),
    //                 'marks' => $question->mark,
    //             ];
    //         });

    //     } catch (\Exception $e) {
    //         Log::error('Error loading exam questions', [
    //             'error' => $e->getMessage(),
    //             'student_id' => $this->student->student_id ?? null,
    //             'exam_id' => $this->exam->id ?? null
    //         ]);

    //         // If there's an error, ensure we at least have an empty questions array
    //         $this->questions = [];
    //     }
    // }
    public function loadQuestions()
    {
        try {
            // Load flagged questions for this session
            $this->flaggedQuestions = \App\Models\ExamSessionFlag::where('exam_session_id', $this->examSession->id)
                ->pluck('question_id')
                ->toArray();

            if (! $this->readOnlyMode) {
                app(\App\Services\Exams\SessionQuestionAssignment::class)->ensure($this->examSession);
            }
            $examQuestions = $this->examSession->sessionQuestions()
                ->with(['question.options', 'question.attachments'])
                ->get()->pluck('question');

            // Map the questions to the format expected by the view
            $this->questions = $examQuestions->map(function ($question) {
                // Get the response for this question if it exists
                $response = $this->responses[$question->id] ?? null;

                return [
                    'id' => $question->id,
                    'question' => $question->question_text,
                    'media' => $question->mediaAttachments(),
                    'table_data' => $question->tables->first()?->metadata,
                    'options' => $question->options->toArray(),
                    'marks' => $question->mark,
                ];
            })->values()->toArray();

            Log::info('Questions loaded successfully', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'final_question_count' => count($this->questions),
                'has_question_sets' => $this->exam->questionSets()->exists(),
                'question_set_count' => $this->exam->questionSets()->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Error loading exam questions', [
                'error' => $e->getMessage(),
                'student_id' => $this->student->student_id ?? null,
                'exam_id' => $this->exam->id ?? null,
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Navigation for one-by-one theme
     */
    public function nextQuestion(): void
    {
        if ($this->currentIndex < max(0, count($this->questions) - 1)) {
            $this->currentIndex++;
        }
    }

    public function prevQuestion(): void
    {
        if ($this->currentIndex > 0) {
            $this->currentIndex--;
        }
    }

    public function goToQuestion(int $index): void
    {
        if ($index >= 0 && $index < count($this->questions)) {
            $this->currentIndex = $index;
        }
    }

    public function storeResponse($questionId, $answer)
    {
        try {
            $this->ensureRegisteredDeviceAccess();

            // If in read-only mode, don't allow any changes to responses
            if ($this->readOnlyMode) {
                // Log attempt to modify in read-only mode
                Log::warning('Attempt to modify exam in read-only mode', [
                    'session_id' => $this->examSession->id,
                    'student_id' => $this->student->student_id,
                    'question_id' => $questionId,
                ]);

                return;
            }

            // TEMPORARY CHANGE (May 12, 2025): Removed time expiration restrictions to allow students
            // to save their answers at all times during ongoing exams. This bypasses the normal checks
            // for exam expiration to ensure students can submit even after the timer ends.
            // TODO: Restore proper time restrictions after current exam period.

            /* Original code commented out:
            // Check if the exam is expired but has extra time
            $hasExtraTime = $this->examSession && $this->examSession->extra_time_minutes > 0;
            $isExpired = $this->isExamExpired();

            // Don't process responses if exam is expired and has no extra time
            if ($isExpired && !$hasExtraTime) {
                Log::info('Response not saved - exam is expired without extra time', [
                    'session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                    'student_id' => $this->user->id
                ]);
                return;
            }
            */

            // Enhanced logging to track response pattern for debugging auto-submission issue
            $currentAnsweredCount = count(array_filter($this->responses));
            Log::info('Saving exam response', [
                'session_id' => $this->examSession->id,
                'question_id' => $questionId,
                'answer' => $answer,
                'student_id' => $this->user->id,
                'current_answered_count' => $currentAnsweredCount + 1, // +1 for the one being saved
                'total_questions' => count($this->questions),
                'exam_expired' => $this->isExamExpired(),
                'has_extra_time' => $this->examSession && $this->examSession->extra_time_minutes > 0,
                'timestamp' => now()->toDateTimeString(),
            ]);

            // Get the option details to store the text for data integrity
            $option = \App\Models\Option::find($answer);
            $optionText = $option ? $option->option_text : null;

            // Create or update the response in the database
            $response = Response::updateOrCreate(
                [
                    'exam_session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                    'student_id' => $this->user->id,
                ],
                [
                    'selected_option' => $answer,
                    'option_id' => $answer, // Store as integer for relationship
                    'selected_option_text' => $optionText, // Store text for historical integrity
                ]
            );

            // Update the responses array in memory
            $this->responses[$questionId] = $answer;

            // Store in session as backup
            session()->put('responses', $this->responses);

            // Dispatch browser event in Laravel 12 format
            $this->dispatch('responseUpdated');
        } catch (\Throwable $th) {
            // Log any errors that occur
            Log::error('Error storing exam response', [
                'error' => $th->getMessage(),
                'question_id' => $questionId,
                'student_id' => $this->user->id ?? null,
            ]);
            report($th);
        }
    }

    /**
     * Toggle flag for a specific question
     */
    public function toggleFlag($questionId)
    {
        try {
            if ($this->readOnlyMode) {
                return ['success' => false, 'message' => 'Exam is in read-only mode'];
            }

            // Validate question belongs to this exam session
            $validQuestionIds = \App\Models\ExamSessionQuestion::where('exam_session_id', $this->examSession->id)
                ->pluck('question_id')
                ->toArray();

            if (! in_array($questionId, $validQuestionIds)) {
                return ['success' => false, 'message' => 'Invalid question'];
            }

            // Check if already flagged
            $existingFlag = \App\Models\ExamSessionFlag::where('exam_session_id', $this->examSession->id)
                ->where('question_id', $questionId)
                ->first();

            if ($existingFlag) {
                // Unflag
                $existingFlag->delete();
                $this->flaggedQuestions = array_values(array_diff($this->flaggedQuestions, [$questionId]));

                Log::info('V1: Question unflagged', [
                    'session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                ]);

                return ['success' => true, 'flagged' => false, 'message' => 'Question unflagged'];
            } else {
                // Flag
                \App\Models\ExamSessionFlag::create([
                    'exam_session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                ]);
                $this->flaggedQuestions[] = $questionId;

                Log::info('V1: Question flagged', [
                    'session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                ]);

                return ['success' => true, 'flagged' => true, 'message' => 'Question flagged for review'];
            }
        } catch (\Throwable $th) {
            Log::error('V1 Toggle Flag Error', [
                'exam_session_id' => $this->examSession->id,
                'question_id' => $questionId,
                'error' => $th->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $th->getMessage(),
            ];
        }
    }

    /**
     * Clear response for a specific question
     */
    public function clearResponse($questionId)
    {
        try {
            if ($this->readOnlyMode) {
                return ['success' => false, 'message' => 'Exam is in read-only mode'];
            }

            // Validate question belongs to this exam session
            $validQuestionIds = \App\Models\ExamSessionQuestion::where('exam_session_id', $this->examSession->id)
                ->pluck('question_id')
                ->toArray();

            if (! in_array($questionId, $validQuestionIds)) {
                return ['success' => false, 'message' => 'Invalid question'];
            }

            // Delete the response
            $deleted = Response::where('exam_session_id', $this->examSession->id)
                ->where('question_id', $questionId)
                ->where('student_id', $this->user->id)
                ->delete();

            if ($deleted) {
                // Update local responses array
                unset($this->responses[$questionId]);

                // Update session
                session()->put('responses', $this->responses);

                Log::info('V1: Response cleared', [
                    'session_id' => $this->examSession->id,
                    'question_id' => $questionId,
                ]);

                // Dispatch event to update UI
                $this->dispatch('responseCleared', questionId: $questionId);

                return ['success' => true, 'message' => 'Response cleared successfully'];
            }

            return ['success' => false, 'message' => 'No response to clear'];

        } catch (\Throwable $th) {
            Log::error('V1 Clear Response Error', [
                'exam_session_id' => $this->examSession->id,
                'question_id' => $questionId,
                'error' => $th->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $th->getMessage(),
            ];
        }
    }

    public function submitExam()
    {
        try {
            $this->ensureRegisteredDeviceAccess();

            // Enhanced logging to track submission details
            $answeredCount = count(array_filter($this->responses));
            $totalQuestions = count($this->questions);

            Log::info('Exam submission initiated', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'exam_id' => $this->exam->id,
                'total_questions' => $totalQuestions,
                'answered_count' => $answeredCount,
                'unanswered_count' => $totalQuestions - $answeredCount,
                'exam_expired' => $this->examExpired,
                'read_only_mode' => $this->readOnlyMode,
                'remaining_time_seconds' => $this->calculateRemainingTime(),
                'submission_time' => now()->toDateTimeString(),
                'user_agent' => request()->userAgent(),
                'ip_address' => request()->ip(),
            ]);

            // Serialize the final score with other saves/submissions. A delayed
            // manual click must never undo an earlier automatic submission.
            $score = \Illuminate\Support\Facades\DB::transaction(function () {
                $locked = ExamSession::query()->lockForUpdate()->findOrFail($this->examSession->id);
                if ((int) $locked->student_id !== (int) $this->user->id) {
                    throw new \DomainException('Invalid examination session.');
                }
                if ($locked->completed_at && ! ($locked->completed_at->isFuture() && ! $locked->auto_submitted)) {
                    return $locked->score;
                }
                $score = app(\App\Services\ResultsService::class)
                    ->calculateOnlineExamScore($locked)['correct_answers'];
                $locked->update(['completed_at' => now(), 'score' => $score, 'auto_submitted' => false]);

                return $score;
            }, 3);

            // Log successful exam submission with detailed info
            Log::info('Exam manually submitted successfully', [
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
                'score' => $score,
                'question_count' => $totalQuestions,
                'answered_count' => $answeredCount,
                'completion_rate' => round(($answeredCount / $totalQuestions) * 100, 2).'%',
            ]);

            session()->flash('message', 'Exam submitted successfully.');

            return redirect()->route('take-exam');
        } catch (\Throwable $th) {
            // Handle submission errors
            Log::error('Error submitting exam', [
                'error' => $th->getMessage(),
                'session_id' => $this->examSession->id,
                'student_id' => $this->student->student_id,
            ]);

            session()->flash('error', 'Failed to submit exam. Please try again.');
            report($th);
        }
    }

    public function calculateScore()
    {
        $resultsService = app(\App\Services\ResultsService::class);
        $result = $resultsService->calculateOnlineExamScore($this->examSession);

        return $result['correct_answers'];
    }

    public function calculateScoreLegacy()
    {
        $score = 0;

        foreach ($this->responses as $questionId => $answer) {
            $question = $this->exam->questions()->find($questionId);
            if ($question && $answer == $question->correct_option) {
                $score += $question->mark;
            }
        }

        return $score;
    }

    public function calculateRemainingTime()
    {
        // Use the adjusted completion time (which includes extra time) from the model
        $adjustedCompletionTime = $this->examSession->adjustedCompletionTime;
        $currentTime = Carbon::now();

        // If the adjusted completion time is in the past, return 0
        if ($currentTime->gt($adjustedCompletionTime)) {
            return 0;
        }

        return $currentTime->diffInSeconds($adjustedCompletionTime);
    }

    /**
     * Get remaining time for the exam (ISO format)
     * This is a backward-compatibility method for the deprecated timer system
     * It will be removed once the new timer system is fully integrated across all environments
     *
     * @return string ISO 8601 format datetime string
     *
     * @deprecated Since May 12, 2025 - Use the new ExamTimerService instead
     */
    public function getRemainingTime()
    {
        try {
            // Log deprecated method call for monitoring
            Log::info('Deprecated getRemainingTime method called', [
                'session_id' => $this->examSession->id ?? null,
                'student_id' => $this->student->student_id ?? null,
                'exam_id' => $this->exam->id ?? null,
            ]);

            // Get the actual start time from when the student started the exam
            $startedAt = Carbon::parse($this->examSession->started_at);

            // Calculate the expected completion time based on the exam duration
            $examDuration = (int) $this->exam->duration;
            $extraTime = (int) $this->examSession->extra_time_minutes;
            $totalDuration = $examDuration + $extraTime;

            // Use the authoritative deadline, including deferred restoration.
            $adjustedCompletionTime = $this->examSession->adjusted_completion_time;

            // Set the values for the view
            $this->timerStart = $startedAt;
            $this->timerFinish = $adjustedCompletionTime;
            $this->startedAt = $startedAt->format('l, jS F Y h:i A');
            $this->estimatedEndTime = $adjustedCompletionTime->format('l, jS F Y h:i A');

            // Calculate remaining time in seconds
            $currentTime = Carbon::now();
            $remainingSeconds = 0;

            if ($currentTime->lt($adjustedCompletionTime)) {
                $remainingSeconds = $currentTime->diffInSeconds($adjustedCompletionTime);
            }

            // Convert to hours, minutes, seconds
            $this->hours = floor($remainingSeconds / 3600);
            $this->minutes = floor(($remainingSeconds % 3600) / 60);
            $this->seconds = $remainingSeconds % 60;

            return $adjustedCompletionTime->toIso8601String();
        } catch (\Exception $e) {
            Log::error('Error calculating remaining time', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return now()->addHour()->toIso8601String();
        }
    }

    /**
     * Handle automatic exam submission when time expires
     * This method is triggered by the new timer component via Livewire event
     */
    public function examTimeExpired()
    {
        try {
            $this->ensureRegisteredDeviceAccess();
            $result = \Illuminate\Support\Facades\DB::transaction(function () {
                $locked = ExamSession::query()->lockForUpdate()->findOrFail($this->examSession->id);
                if ((int) $locked->student_id !== (int) $this->user->id) {
                    throw new \DomainException('Invalid examination session.');
                }
                if ($locked->completed_at && ! ($locked->completed_at->isFuture() && ! $locked->auto_submitted)) {
                    return ['success' => true, 'submittedAt' => $locked->completed_at->toIso8601String()];
                }
                $deadline = $locked->adjusted_completion_time;
                if (! $deadline || now()->lt($deadline)) {
                    return ['success' => false, 'error' => 'Examination time has not expired.'];
                }

                $submittedAt = now();
                $score = app(\App\Services\ResultsService::class)
                    ->calculateOnlineExamScore($locked)['correct_answers'];
                $locked->update([
                    'completed_at' => $submittedAt,
                    'score' => $score,
                    'auto_submitted' => true,
                ]);

                return ['success' => true, 'submittedAt' => $submittedAt->toIso8601String()];
            }, 3);

            if ($result['success']) {
                $this->examExpired = true;
                $this->timeExpiredAt = now();
            }

            return $result;
        } catch (\Throwable $e) {
            Log::error('Error handling exam expiration', [
                'error' => $e->getMessage(),
                'session_id' => $this->examSession->id ?? null,
            ]);

            return ['success' => false, 'error' => 'Failed to process exam submission.'];
        }
    }

    /**
     * Check if the exam is expired or completed
     */
    public function isExamExpired()
    {
        // First check if extra time has been recently added
        $extraTimeAdded = $this->examSession && $this->examSession->extra_time_minutes > 0 &&
                          $this->examSession->extra_time_added_at &&
                          Carbon::parse($this->examSession->extra_time_added_at)->isToday();

        // If extra time was added recently, treat the exam as active regardless of completed_at
        if ($extraTimeAdded && Carbon::now()->lt($this->examSession->adjustedCompletionTime)) {
            Log::info('Exam is active due to recently added extra time', [
                'session_id' => $this->examSession->id ?? null,
                'extra_time_minutes' => $this->examSession->extra_time_minutes,
                'extra_time_added_at' => $this->examSession->extra_time_added_at,
                'adjustedCompletionTime' => $this->examSession->adjustedCompletionTime,
            ]);

            return false;
        }

        // Don't count an exam as expired if completed_at is in the future (meaning it's the scheduled end time)
        if ($this->examSession && $this->examSession->completed_at && Carbon::parse($this->examSession->completed_at)->isFuture()) {
            Log::info('Exam is not expired because completed_at is in the future');

            return false;
        }

        // Always use adjustedCompletionTime which includes any extra time
        if ($this->examSession && $this->examSession->adjustedCompletionTime && Carbon::now()->lt($this->examSession->adjustedCompletionTime)) {
            Log::info('Exam is not expired - still within adjusted completion time');

            return false;
        }

        // Check if the exam was explicitly marked as completed with score
        if ($this->examSession && $this->examSession->completed_at && $this->examSession->score !== null) {
            Log::info('Exam is expired because it was submitted with a score');

            return true;
        }

        // Check if the current time is past the adjusted completion time
        if ($this->examSession && Carbon::now()->gt($this->examSession->adjustedCompletionTime)) {
            Log::info('Exam is expired because current time is past adjustedCompletionTime');

            return true;
        }

        Log::info('Exam is active and not expired');

        return false;
    }

    public function render()
    {
        // If there's a device conflict, show the device conflict view
        if ($this->deviceConflict) {
            return view('livewire.exam-device-conflict');
        }

        // For read-only mode (completed exams), use a different view
        if ($this->readOnlyMode) {
            return view('livewire.exam-review-mode', [
                'questions' => $this->questions,
                'exam' => $this->exam,
                'examSession' => $this->examSession,
                'student' => $this->student,
                'student_index' => $this->student_index,
                'responses' => $this->responses,
            ]);
        }

        // Refresh the remaining time on each render for active exams
        $this->calculateRemainingTime();

        // Update last activity time on each render
        $this->heartbeat();

        // Themed exam view for active exams
        $view = $this->theme === 'one-by-one'
            ? 'livewire.online-examination-one'
            : 'livewire.online-examination';

        return view($view, [
            'questions' => $this->questions,
            'exam' => $this->exam,
            'remainingTime' => $this->remainingTime,
            'examExpired' => $this->isExamExpired(),
            'hasExtraTime' => $this->examSession && $this->examSession->extra_time_minutes > 0,
            'canStillSubmit' => $this->examSession && $this->examSession->extra_time_minutes > 0 && Carbon::now()->lt($this->examSession->adjustedCompletionTime),
            'extraTimeMinutes' => $this->examSession ? $this->examSession->extra_time_minutes : 0,
            'flaggedQuestions' => $this->flaggedQuestions,
        ]);
    }
}
