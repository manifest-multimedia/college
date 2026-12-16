<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\Option;
use App\Models\Response;
use App\Services\ResultsService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExamSubmission
{
    public const NOT_EXPIRED = 1001;

    /** Final answer changes, grading and the receipt share the same session lock and transaction. */
    public function submit(int $id, Request $request, int $revision, array $snapshot, array $changes, bool $automaticRequest = false): array
    {
        return DB::transaction(function () use ($id, $request, $revision, $snapshot, $changes, $automaticRequest) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($id);
            app(ExamBrowserAccess::class)->assertSession($request, $session, allowRecovery: true);
            $assigned = $session->sessionQuestions()->pluck('question_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $snapshot = $this->normalize($snapshot, $assigned);
            $changes = $this->normalize($changes, $assigned);
            if (! $assigned || array_keys($snapshot) !== $assigned || array_diff_assoc($changes, $snapshot)) {
                throw new DomainException('The examination paper has changed. Contact your invigilator.');
            }

            $completed = $this->completed($session);
            $deadline = $session->adjusted_completion_time;
            if ($completed || ($deadline && now()->gte($deadline))) {
                // Never apply late changes. Finalize from what the server already received.
                $receipt = $completed ? $this->currentReceipt($session) : $this->expireLocked($session);
                if (! $receipt) {
                    // Pre-rollout results have no contemporaneous receipt. Keep late evidence
                    // without manufacturing a receipt or changing the historical grade.
                    if ($completed && $deadline && now()->gte($deadline) && ! $this->waitingForRestoration($session)) {
                        [$saved] = $this->savedSnapshot($session, $assigned);
                        $diff = array_filter($snapshot, fn ($value, $id) => $saved[$id] !== $value, ARRAY_FILTER_USE_BOTH);
                        if ($diff) app(AnswerRecoveryEvidence::class)->record($id, (int) $session->student_id, $diff);
                        return ['success' => false, 'recovery_recorded' => (bool) $diff,
                            'message' => $diff ? 'Late response evidence was recorded for review. This historical exam has no submission receipt. Contact your administrator.' : 'This historical exam has no submission receipt. Contact your administrator.'];
                    }
                    throw new DomainException('The examination is closed or awaiting restoration. Contact your invigilator.');
                }
                return $this->reconcile($session, $receipt, $snapshot);
            }

            if ($automaticRequest) {
                throw new DomainException('The server reports that you still have examination time. Refresh the examination timer or notify your invigilator.', self::NOT_EXPIRED);
            }

            if ($request->session()->get(ExamBrowserAccess::GRANT.'.recovery_only')) {
                throw new DomainException('This recovery login cannot modify an active examination. Sign in again to resume.');
            }

            if ($this->waitingForRestoration($session) || $revision !== (int) $session->answer_sync_revision) {
                throw new DomainException('The server has a different response revision. Keep this page open and contact your invigilator.');
            }
            app(SessionAnswerPersistence::class)->assertWritable($session, (int) $session->student_id);
            if ($changes) {
                app(SessionAnswerPersistence::class)->saveLocked($session, (int) $session->student_id, $changes, allowClear: true);
                $session->forceFill(['answer_sync_revision' => $revision + 1, 'answer_sync_hash' => $this->hash($changes), 'last_activity' => now(), 'last_answer_sync_at' => now()])->save();
            }
            [$saved, $invalid] = $this->savedSnapshot($session, $assigned);
            if ($invalid || $saved !== $snapshot) {
                // The transaction rolls back even the newly submitted changes.
                throw new DomainException('The saved answers do not match this paper. Keep this page open and contact your invigilator.');
            }
            return $this->reconcile($session, $this->finish($session, false, $assigned, $saved, $invalid), $snapshot);
        }, 3);
    }

    /** The scheduler can finalize independently of a browser. A browser caller still needs its grant. */
    public function expire(int $id, ?Request $request = null): ?object
    {
        return DB::transaction(function () use ($id, $request) {
            $session = ExamSession::query()->lockForUpdate()->find($id);
            if (! $session) return null;
            if ($request) app(ExamBrowserAccess::class)->assertSession($request, $session);
            return $this->completed($session) ? $this->currentReceipt($session) : $this->expireLocked($session);
        }, 3);
    }

    private function expireLocked(ExamSession $session): ?object
    {
        if (! $session->started_at || ! in_array($session->exam?->status, ['active', 'completed'], true)
            || $this->waitingForRestoration($session) || ! $session->adjusted_completion_time
            || now()->lt($session->adjusted_completion_time)) return null;

        $assigned = $session->sessionQuestions()->reorder()->pluck('question_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        [$saved, $invalid] = $this->savedSnapshot($session, $assigned);
        return $this->finish($session, true, $assigned, $saved, $invalid);
    }

    private function completed(ExamSession $session): bool
    {
        return (bool) ($session->completed_at && ! ($session->completed_at->isFuture() && ! $session->auto_submitted));
    }

    private function waitingForRestoration(ExamSession $session): bool
    {
        return DB::table('exam_session_resume_requests')->where('exam_session_id', $session->id)->whereNull('activated_at')->exists();
    }

    private function currentReceipt(ExamSession $session): ?object
    {
        return DB::table('exam_submission_receipts')->where('exam_session_id', $session->id)
            ->where('submitted_at', $session->completed_at)->orderByDesc('id')->first();
    }

    private function normalize(array $answers, array $assigned): array
    {
        $allowed = array_fill_keys($assigned, true);
        $optionIds = array_values(array_unique(array_filter($answers, fn ($value) => $value !== null)));
        $options = Option::query()->whereIn('id', $optionIds)->pluck('question_id', 'id');
        $normalized = [];
        foreach ($answers as $question => $option) {
            if (! isset($allowed[$question]) || (string) (int) $question !== (string) $question ||
                ($option !== null && ((int) $options->get($option) !== (int) $question))) {
                throw new DomainException('An answer does not belong to the assigned examination paper.');
            }
            $normalized[(int) $question] = $option === null ? null : (int) $option;
        }
        ksort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    private function savedSnapshot(ExamSession $session, array $assigned): array
    {
        $saved = array_fill_keys($assigned, null);
        $invalid = 0;
        $seen = [];
        $rows = Response::where('exam_session_id', $session->id)->orderBy('id')->get();
        $optionQuestions = $assigned ? Option::whereIn('id', $rows->pluck('selected_option')->filter()->unique())->pluck('question_id', 'id') : collect();
        foreach ($rows as $row) {
            $question = (int) $row->question_id;
            if ((int) $row->student_id !== (int) $session->student_id ||
                ($assigned && ! array_key_exists($question, $saved)) || isset($seen[$question])) {
                $invalid++;
                continue;
            }
            $seen[$question] = true;
            $saved[$question] = $row->selected_option === null ? null : (int) $row->selected_option;
            if ($assigned && $saved[$question] !== null && (int) $optionQuestions->get($saved[$question]) !== $question) $invalid++;
        }
        ksort($saved, SORT_NUMERIC);
        return [$saved, $invalid];
    }

    private function countAnswered(array $answers): int
    {
        return count(array_filter($answers, fn ($value) => $value !== null));
    }

    private function hash(array $answers): string
    {
        return hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR));
    }

    private function finish(ExamSession $session, bool $automatic, array $assigned, array $saved, int $invalid): object
    {
        $now = now();
        // Preserve the established scoring engine; anomalies are flagged, not silently repaired.
        $score = app(ResultsService::class)->calculateOnlineExamScore($session)['correct_answers'];
        $session->update(['completed_at' => $now, 'auto_submitted' => $automatic, 'score' => $score]);
        $receiptId = DB::table('exam_submission_receipts')->insertGetId([
            'reference' => (string) Str::uuid(), 'exam_session_id' => $session->id, 'submitted_at' => $now,
            'automatic' => $automatic, 'answer_revision' => (int) $session->answer_sync_revision,
            'assigned_count' => count($assigned) ?: (int) ($session->exam->questions_per_session ?? 0),
            'saved_count' => $this->countAnswered($saved), 'score_at_submission' => $score,
            'invalid_response_count' => $invalid, 'saved_answers' => json_encode($saved, JSON_THROW_ON_ERROR),
            'saved_hash' => $this->hash($saved),
        ]);
        return DB::table('exam_submission_receipts')->find($receiptId);
    }

    private function reconcile(ExamSession $session, object $receipt, array $snapshot): array
    {
        $saved = json_decode($receipt->saved_answers, true, 512, JSON_THROW_ON_ERROR);
        $diff = array_filter($snapshot, fn ($value, $id) => ! array_key_exists($id, $saved) || $saved[$id] !== $value, ARRAY_FILTER_USE_BOTH);
        if ($diff) {
            DB::table('exam_submission_discrepancies')->insertOrIgnore([
                'receipt_id' => $receipt->id, 'client_hash' => $this->hash($snapshot),
                'client_answered_count' => $this->countAnswered($snapshot), 'different_count' => count($diff),
                'different_answers' => json_encode($diff, JSON_THROW_ON_ERROR), 'received_at' => now(),
            ]);
            // Preserve unverified differences using the existing authorized recovery process.
            if ($session->adjusted_completion_time && now()->gte($session->adjusted_completion_time)
                && ! $this->waitingForRestoration($session)) {
                app(AnswerRecoveryEvidence::class)->record($session->id, (int) $session->student_id, $diff);
            }
        } elseif (! $receipt->browser_confirmed_at) {
            DB::table('exam_submission_receipts')->where('id', $receipt->id)->update(['browser_confirmed_at' => now()]);
        }
        return ['success' => true, 'reference' => $receipt->reference, 'submitted_at' => $receipt->submitted_at,
            'automatic' => (bool) $receipt->automatic, 'saved_count' => (int) $receipt->saved_count,
            'client_count' => $this->countAnswered($snapshot), 'different_count' => count($diff),
            'review_required' => (bool) ($diff || $receipt->invalid_response_count), 'revision' => (int) $receipt->answer_revision];
    }
}
