<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamSession;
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

        try {
            // A heartbeat is read-only. Avoid the Exam retrieved observer, which
            // can recheck the question bank or write schedule status on each poll.
            // The scheduler and examination login still manage exam transitions.
            $examSession = Exam::withoutEvents(fn () => ExamSession::with('exam')->find($request->exam_session_id));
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
                'exam_session_id' => $request->exam_session_id,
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

        try {
            $examSession = ExamSession::findOrFail($request->exam_session_id);

            abort_unless($request->user() && (int) $examSession->student_id === (int) $request->user()->id, 403);

            // Check if the exam is actually expired
            if ($examSession->adjustedCompletionTime->gt(now())) {
                return response()->json([
                    'error' => 'Cannot submit exam that is not expired',
                    'isActive' => true,
                    'endTimeIso' => $examSession->adjustedCompletionTime->toIso8601String(),
                ], 400);
            }

            // Use the same scoring engine as manual Livewire submissions.
            $score = app(\App\Services\ResultsService::class)->calculateOnlineExamScore($examSession)['correct_answers'];
            $responses = $examSession->responses;

            // Update the session with completion info
            $examSession->update([
                'completed_at' => now(),
                'score' => $score,
                'auto_submitted' => true,
            ]);

            Log::info('Exam auto-submitted via API due to time expiration', [
                'session_id' => $examSession->id,
                'score' => $score,
                'responses_count' => $responses->count(),
                'completion_time' => now()->toDateTimeString(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Exam submitted successfully',
                'submittedAt' => now()->toIso8601String(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error auto-submitting exam', [
                'error' => $e->getMessage(),
                'exam_session_id' => $request->exam_session_id,
            ]);

            return response()->json([
                'error' => 'Failed to submit exam',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
