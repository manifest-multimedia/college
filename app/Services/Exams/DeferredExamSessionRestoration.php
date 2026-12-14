<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class DeferredExamSessionRestoration
{
    public function schedule(int $sessionId, int $minutes, string $reason): void
    {
        $reviewer = Auth::user();
        if (! $reviewer || ! $reviewer->hasAnyRole(['System', 'Super Admin', 'Administrator', 'Lecturer'])) {
            throw new AccessDeniedHttpException;
        }

        $reason = trim($reason);
        if ($minutes < 5 || $minutes > 120 || mb_strlen($reason) < 5 || mb_strlen($reason) > 4000) {
            throw new DomainException('Provide 5–120 minutes and an investigation reason of 5–4000 characters.');
        }

        DB::transaction(function () use ($sessionId, $minutes, $reason, $reviewer) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            $exam = $session->exam;
            if ($exam->status === 'completed' || ($exam->end_date && now()->gte($exam->end_date))) {
                throw new DomainException('The examination has closed; the session cannot be restored.');
            }
            if (! $session->completed_at && $session->adjusted_completion_time && now()->lt($session->adjusted_completion_time)) {
                throw new DomainException('This examination session is already active.');
            }
            if (DB::table('exam_session_resume_requests')->where('exam_session_id', $sessionId)
                ->whereNull('activated_at')->exists()) {
                throw new DomainException('This session already has a pending restoration.');
            }

            DB::table('exam_session_resume_requests')->insert([
                'exam_session_id' => $sessionId,
                'requested_by' => $reviewer->id,
                'minutes' => $minutes,
                'reason' => $reason,
                'requested_at' => now(),
                'previous_completed_at' => $session->completed_at,
                'previous_score' => $session->score,
                'previous_extra_time_minutes' => (int) $session->extra_time_minutes,
            ]);
        }, 3);
    }

    /** Start an approved restoration only when the candidate opens their paper. */
    public function activate(int $sessionId, int $studentUserId): bool
    {
        return DB::transaction(function () use ($sessionId, $studentUserId) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            if ((int) $session->student_id !== $studentUserId) {
                throw new AccessDeniedHttpException;
            }
            $pending = DB::table('exam_session_resume_requests')->where('exam_session_id', $sessionId)
                ->whereNull('activated_at')->lockForUpdate()->first();
            if (! $pending) {
                return false;
            }

            $exam = $session->exam;
            $now = now();
            if ($exam->status === 'completed' || ($exam->end_date && $now->gte($exam->end_date))) {
                throw new DomainException('The examination has closed; restoration cannot begin.');
            }

            $deadline = $now->copy()->addMinutes($pending->minutes);
            if ($exam->end_date && $deadline->gt($exam->end_date)) {
                $deadline = $exam->end_date->copy();
            }

            $session->update([
                'completed_at' => null,
                'auto_submitted' => false,
                'score' => null,
                'extra_time_minutes' => 0,
                'resume_base_extra_minutes' => 0,
                'resume_deadline_at' => $deadline,
                'extra_time_added_at' => $now,
                'extra_time_added_by' => $pending->requested_by,
                'is_restored' => true,
                'restored_at' => $now,
            ]);

            DB::table('exam_session_resume_requests')->where('id', $pending->id)->update([
                'activated_at' => $now,
                'deadline_at' => $deadline,
            ]);

            return true;
        }, 3);
    }
}
