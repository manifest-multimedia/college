<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Services\Exams\ExamSubmission;
use App\Services\Exams\ExamLiveProgress;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ExamTimerController extends Controller
{
    /**
     * Check the current status of an exam timer
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkStatus(Request $request)
    {
        $request->validate([
            'exam_session_id' => 'required|integer|min:1',
        ]);
        return $this->status($request, (int) $request->exam_session_id);
    }

    public function checkBrowserStatus(Request $request, int $session)
    {
        return $this->status($request, $session, true);
    }

    private function status(Request $request, int $session, bool $collectProgress = false)
    {

        try {
            // The legacy status check is read-only. Avoid the Exam retrieved observer, which
            // can recheck the question bank or write schedule status on each poll.
            // The scheduler and examination login still manage exam transitions.
            $examSession = Exam::withoutEvents(fn () => ExamSession::with('exam')->find($session));
            if (! $examSession) {
                return response()->json(['message' => 'Invalid examination session.', 'errors' => ['exam_session_id' => ['Invalid examination session.']]], 422);
            }

            $deadline = $examSession->adjustedCompletionTime;
            if (! $deadline) {
                return response()->json(['message' => 'Examination timer is not available.'], 409);
            }
            $serverTime = now();
            $isActive = $deadline->gt($serverTime);
            $serverTimeIso = $serverTime->toIso8601String();

            if ($collectProgress) {
                try {
                    app(ExamLiveProgress::class)->record($request, $examSession);
                } catch (\Throwable $e) {
                    // Optional monitoring must never interrupt authoritative
                    // timer checks; avoid a burst of log writes during outages.
                    if (random_int(1, 100) === 1) Log::warning('Exam live progress unavailable', ['exception' => get_class($e)]);
                }
            }

            return response()->json([
                'isActive' => $isActive,
                'endTimeIso' => $deadline->toIso8601String(),
                'serverTimeIso' => $serverTimeIso,
                'currentServerTime' => $serverTimeIso,
                'hasExtraTime' => $examSession->extra_time_minutes > 0,
                'extraTimeMinutes' => (int) $examSession->extra_time_minutes,
                'remainingSeconds' => $isActive ? max(0, (int) $serverTime->diffInSeconds($deadline, false)) : 0,
            ])->header('Cache-Control', 'private, no-store');
        } catch (\Exception $e) {
            Log::error('Error checking exam timer status', [
                'error' => $e->getMessage(),
                'exam_session_id' => $session,
            ]);

            return response()->json([
                'error' => 'Failed to check exam timer status',
            ], 500);
        }
    }

    /**
     * Check for and return extra time information
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkExtraTime(Request $request)
    {
        $request->validate([
            'exam_session_id' => 'required|exists:exam_sessions,id',
        ]);

        try {
            $examSession = ExamSession::findOrFail($request->exam_session_id);

            // Calculate base end time (without extra time)
            $startTime = Carbon::parse($examSession->started_at);
            $baseEndTime = $startTime->copy()->addMinutes($examSession->exam->duration);

            // Get adjusted end time (with extra time)
            $adjustedEndTime = $examSession->adjustedCompletionTime;

            // Check if extra time was recently added (within last 5 minutes)
            $recentlyAdded = false;
            $addedAgo = null;

            if ($examSession->extra_time_added_at) {
                $recentlyAdded = $examSession->extra_time_added_at->diffInMinutes(now()) < 5;
                $addedAgo = $examSession->extra_time_added_at->diffForHumans();
            }

            return response()->json([
                'hasExtraTime' => $examSession->extra_time_minutes > 0,
                'extraMinutes' => $examSession->extra_time_minutes,
                'baseEndTime' => $baseEndTime->toIso8601String(),
                'newEndTime' => $adjustedEndTime->toIso8601String(),
                'recentlyAdded' => $recentlyAdded,
                'addedAgo' => $addedAgo,
                'currentServerTime' => now()->toIso8601String(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error checking exam extra time', [
                'error' => $e->getMessage(),
                'exam_session_id' => $request->exam_session_id,
            ]);

            return response()->json([
                'error' => 'Failed to check extra time',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Submit exam due to time expiration
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function submitExam(Request $request)
    {
        $request->validate([
            'exam_session_id' => 'required|exists:exam_sessions,id',
        ]);

        $examSession = ExamSession::findOrFail($request->exam_session_id);
        abort_unless($request->user() && (int) $examSession->student_id === (int) $request->user()->id, 403);

        try {
            // Check if the exam is actually expired
            $deadline = $examSession->adjustedCompletionTime;
            if (! $deadline || $deadline->gt(now())) {
                return response()->json([
                    'error' => 'Cannot submit exam that is not expired',
                    'isActive' => true,
                    'endTimeIso' => $deadline?->toIso8601String(),
                ], 400);
            }

            // Reuse the atomic finalizer. The legacy endpoint must never
            // rewrite completion time or grade after a receipt exists.
            $receipt = app(ExamSubmission::class)->expire($examSession->id);
            if (! $receipt) {
                $examSession->refresh();
                if ($examSession->completed_at && $examSession->completed_at->lte(now())) {
                    return response()->json(['success' => true, 'message' => 'Examination was already submitted.',
                        'submittedAt' => $examSession->completed_at->toIso8601String(), 'historical' => true]);
                }
                return response()->json(['success' => false, 'message' => 'Examination finalization is not available.'], 409);
            }

            return response()->json([
                'success' => true,
                'message' => 'Exam submitted successfully',
                'submittedAt' => Carbon::parse($receipt->submitted_at)->toIso8601String(),
                'reference' => $receipt->reference,
            ]);
        } catch (\Exception $e) {
            Log::error('Error auto-submitting exam', [
                'error' => $e->getMessage(),
                'exam_session_id' => $request->exam_session_id,
            ]);

            return response()->json([
                'error' => 'Failed to submit exam',
            ], 500);
        }
    }
}
