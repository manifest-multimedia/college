<?php

namespace App\Services\Exams;

use App\Models\Exam;
use App\Models\ExamSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use Generator;

/** On-demand, bounded-memory, read-only audit. Never grade or amend a response here. */
final class ExamCohortIntegrityReport
{
    public const FILTERS = [
        'all' => 'All sessions', 'attention' => 'Needs investigation', 'expired_open' => 'Expired, not submitted',
        'active' => 'In progress', 'submitted' => 'Submitted', 'restoration_waiting' => 'Restoration waiting',
        'not_started' => 'Not started', 'discrepancy' => 'Browser discrepancies', 'pending_recovery' => 'Recovery pending',
        'low_completion' => 'Below 50% answered', 'unconfirmed' => 'No browser confirmation',
        'unverified' => 'No current receipt', 'invalid' => 'Invalid records', 'drift' => 'Changed since receipt',
    ];

    public function inspect(Exam $exam, string $filter, string $search, int $page = 1, int $perPage = 25): array
    {
        $asOf = now();
        $counts = array_fill_keys(array_keys(self::FILTERS), 0);
        $counts['overdue'] = $counts['unscored'] = $counts['approved_recovery'] = 0;
        $matched = 0;
        $items = [];
        foreach ($this->rows($exam, $asOf) as $row) {
            $counts['all']++;
            $counts[$row['state']]++;
            foreach (['attention', 'discrepancy', 'pending_recovery', 'low_completion', 'unconfirmed', 'unverified', 'invalid', 'drift', 'overdue', 'unscored', 'approved_recovery'] as $key) {
                $counts[$key] += (int) $row[$key];
            }
            if (! $this->matches($row, $filter, $search)) continue;
            $matched++;
            if ($matched > ($page - 1) * $perPage && count($items) < $perPage) $items[] = $row;
        }
        return ['counts' => $counts, 'as_of' => $asOf, 'sessions' => new LengthAwarePaginator($items, $matched, $perPage, $page)];
    }

    public function matches(array $row, string $filter, string $search): bool
    {
        if ($filter !== 'all' && $row['state'] !== $filter && ! ($row[$filter] ?? false)) return false;
        if ($search === '') return true;
        return str_contains(mb_strtolower(implode(' ', [$row['student_name'], $row['student_number'], $row['user_id'], $row['session_id']])), mb_strtolower($search));
    }

    public function rows(Exam $exam, Carbon $asOf): Generator
    {
        $last = 0;
        // One batch of records and receipt snapshots at a time. Explicitly scope
        // every ancillary query to those session IDs; avoid per-candidate queries.
        while (($sessions = ExamSession::where('exam_id', $exam->id)->where('id', '>', $last)->orderBy('id')->limit(50)
            ->get(['id','exam_id','student_id','started_at','completed_at','score','auto_submitted','extra_time_minutes','resume_deadline_at','resume_base_extra_minutes','last_activity']))->isNotEmpty()) {
            $last = $sessions->last()->id;
            $ids = $sessions->pluck('id');
            $userIds = $sessions->pluck('student_id')->unique();
            $users = DB::table('users')->whereIn('id', $userIds)->get(['id','name','email'])->keyBy('id');
            $studentRows = DB::table('students')->where(fn ($q) => $q->whereIn('user_id', $userIds)
                ->orWhereIn('email', $users->pluck('email')->filter()->unique()))->get(['user_id','student_id','email']);
            $byUser = $studentRows->groupBy('user_id');
            $byEmail = $studentRows->filter(fn ($row) => $row->email)->groupBy(fn ($row) => mb_strtolower($row->email));
            $assigned = DB::table('exam_session_questions')->whereIn('exam_session_id', $ids)->orderBy('id')->get(['exam_session_id', 'question_id'])->groupBy('exam_session_id');
            $responses = DB::table('responses')->whereIn('exam_session_id', $ids)->orderBy('id')->get(['exam_session_id', 'student_id', 'question_id', 'selected_option'])->groupBy('exam_session_id');
            $optionIds = $responses->flatten(1)->pluck('selected_option')->filter(fn ($id) => ctype_digit((string) $id))->unique()->values();
            // Chunk option lookups as a large cohort can have many distinct options.
            $options = collect();
            foreach ($optionIds->chunk(500) as $chunk) {
                $options = $options->union(DB::table('options')->whereIn('id', $chunk)->pluck('question_id', 'id'));
            }
            $waiting = DB::table('exam_session_resume_requests')->whereIn('exam_session_id', $ids)->whereNull('activated_at')->pluck('exam_session_id')->flip();
            $receipts = DB::table('exam_submission_receipts as r')->join('exam_sessions as s', 's.id', '=', 'r.exam_session_id')
                ->whereIn('r.exam_session_id', $ids)->whereColumn('r.submitted_at', 's.completed_at')->orderByDesc('r.id')->get('r.*')->groupBy('exam_session_id');
            $receiptIds = $receipts->flatten(1)->pluck('id');
            $discrepancies = DB::table('exam_submission_discrepancies')->whereIn('receipt_id', $receiptIds)->orderByDesc('id')
                ->get(['receipt_id', 'client_answered_count', 'different_count'])->groupBy('receipt_id');
            $recovery = DB::table('exam_answer_recovery_requests as q')->leftJoin('exam_answer_recovery_decisions as d', 'd.request_id', '=', 'q.id')
                ->whereIn('q.exam_session_id', $ids)->orderBy('d.decided_at')->orderBy('d.id')
                ->get(['q.exam_session_id', 'q.student_id', 'd.decision', 'd.approved_answers', 'd.previous_score', 'd.new_score', 'd.decided_at'])->groupBy('exam_session_id');

            foreach ($sessions as $session) {
                $session->setRelation('exam', $exam);
                $paper = $assigned->get($session->id, collect())->pluck('question_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
                $sessionReceipts = $receipts->get($session->id, collect());
                $currentReceipt = $sessionReceipts->first();
                $candidate = $users->get($session->student_id);
                $matches = $byUser->get($session->student_id, collect());
                if ($matches->isEmpty() && $candidate?->email) $matches = $byEmail->get(mb_strtolower($candidate->email), collect());
                // Do not attach a registration number if identity linkage is ambiguous.
                $number = $matches->count() === 1 ? $matches->first()->student_id : '';
                yield $this->classify($session, $asOf, $paper, $responses->get($session->id, collect()), $options,
                    $waiting->has($session->id), $currentReceipt, $sessionReceipts->count(),
                    $discrepancies->get($currentReceipt?->id, collect()), $recovery->get($session->id, collect()),
                    (string) ($candidate?->name ?? 'Unknown candidate'), (string) $number);
            }
        }
    }

    private function classify(ExamSession $session, Carbon $asOf, array $paper, $responses, $options, bool $waiting, ?object $receipt, int $receiptCount, $discrepancies, $recovery, string $studentName, string $studentNumber): array
    {
        $completed = $session->completed_at && $session->completed_at->lte($asOf);
        $deadline = $session->started_at && ! $completed ? $session->adjusted_completion_time : null;
        $state = match (true) {
            $waiting => 'restoration_waiting', (bool) $completed => 'submitted', ! $session->started_at => 'not_started',
            $deadline && $deadline->lte($asOf) => 'expired_open', default => 'active',
        };
        $overdue = $state === 'expired_open' && $deadline->copy()->addMinutes(2)->lte($asOf);
        // A previous completed attempt must not be passed off as a receipt for
        // an upcoming restoration. Historical requests remain visible separately.
        if ($state !== 'submitted') { $receipt = null; $receiptCount = 0; $discrepancies = collect(); }
        $valid = array_fill_keys($paper, null);
        $seen = [];
        $invalidRows = 0;
        foreach ($responses as $response) {
            $question = (int) $response->question_id;
            $option = (string) $response->selected_option;
            if ((int) $response->student_id !== (int) $session->student_id || ! $question || ($paper && ! array_key_exists($question, $valid))
                || isset($seen[$question]) || ! ctype_digit($option) || (string) (int) $option !== $option || (int) $options->get((int) $option) !== $question) {
                $invalidRows++;
                continue;
            }
            $seen[$question] = true;
            $valid[$question] = (int) $option;
        }
        ksort($valid, SORT_NUMERIC);
        $saved = count($seen);
        $pendingRecovery = $recovery->whereNull('decision')->count();
        $approvedRecovery = $recovery->where('decision', 'approved')->count();
        $rejectedRecovery = $recovery->where('decision', 'rejected')->count();
        $badReceipt = $receiptCount > 1;
        $drift = false;
        $answerDifferences = null;
        $scoreChanged = false;
        $explainedAdditions = 0;
        if ($receipt) {
            $expected = json_decode($receipt->saved_answers, true);
            // Normalize numeric-key order: MySQL JSON can reorder object keys.
            if (! is_array($expected)) {
                $badReceipt = true;
            } else {
                ksort($expected, SORT_NUMERIC);
                $badReceipt = $badReceipt || hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)) !== $receipt->saved_hash
                    || count(array_filter($expected, fn ($value) => $value !== null)) !== (int) $receipt->saved_count;
                $expectedScore = (int) $receipt->score_at_submission;
                // Only recorded, approved additions after this exact receipt
                // may explain changed answers/score. Never excuse overwrites.
                foreach ($recovery as $decision) {
                    if ($decision->decision !== 'approved' || (int) $decision->student_id !== (int) $session->student_id || $decision->decided_at < $receipt->submitted_at) continue;
                    $additions = json_decode($decision->approved_answers, true);
                    if (! is_array($additions) || ! $additions || $decision->previous_score === null || (int) $decision->previous_score !== $expectedScore || $decision->new_score === null) { $badReceipt = true; continue; }
                    $validDecision = true;
                    foreach ($additions as $question => $value) {
                        if (! array_key_exists($question, $expected) || $expected[$question] !== null || ! is_int($value) || $value < 1) { $validDecision = false; break; }
                    }
                    if (! $validDecision) { $badReceipt = true; continue; }
                    foreach ($additions as $question => $value) { $expected[$question] = $value; $explainedAdditions++; }
                    if ($decision->new_score !== null) $expectedScore = (int) $decision->new_score;
                }
                $keys = array_unique(array_merge(array_keys($expected), array_keys($valid)));
                $answerDifferences = count(array_filter($keys, fn ($key) => ! array_key_exists($key, $expected) || ! array_key_exists($key, $valid) || $expected[$key] !== $valid[$key]));
                $scoreChanged = $session->score === null || (int) $session->score !== $expectedScore;
                $drift = $answerDifferences > 0 || $scoreChanged;
            }
        }
        $unscored = $state === 'submitted' && $session->score === null;
        $unverified = $state === 'submitted' && ! $receipt;
        $unconfirmed = $receipt && ! $receipt->browser_confirmed_at;
        $discrepancy = $discrepancies->isNotEmpty();
        $missingPaper = $session->started_at && ! $paper;
        $invalid = $invalidRows > 0 || $missingPaper || $badReceipt || (int) ($receipt?->invalid_response_count ?? 0) > 0;
        $denominator = $receipt ? (int) $receipt->assigned_count : count($paper);
        $lowCompletion = $state === 'submitted' && $denominator > 0 && $saved * 2 < $denominator;
        return [
            'session_id' => $session->id, 'user_id' => $session->student_id, 'student_name' => $studentName, 'student_number' => $studentNumber,
            'state' => $state, 'started_at' => $session->started_at, 'deadline' => $deadline, 'completed_at' => $state === 'submitted' ? $session->completed_at : null,
            'last_activity' => $session->last_activity, 'automatic' => $state === 'submitted' && $session->auto_submitted, 'score' => $session->score,
            'assigned' => count($paper), 'saved' => $saved, 'receipt' => $receipt?->reference, 'receipt_saved' => $receipt?->saved_count,
            'receipt_assigned' => $receipt?->assigned_count, 'receipt_score' => $receipt?->score_at_submission,
            'browser_count' => $discrepancies->first()?->client_answered_count, 'different_count' => $discrepancies->first()?->different_count,
            'pending_count' => $pendingRecovery, 'approved_count' => $approvedRecovery, 'rejected_count' => $rejectedRecovery,
            'invalid_rows' => $invalidRows, 'bad_receipt' => $badReceipt, 'receipt_invalid_rows' => $receipt?->invalid_response_count ?? 0, 'missing_paper' => (bool) $missingPaper,
            'answer_differences' => $answerDifferences, 'score_changed' => $scoreChanged, 'explained_additions' => $explainedAdditions,
            'overdue' => $overdue, 'unscored' => $unscored, 'unverified' => $unverified, 'unconfirmed' => (bool) $unconfirmed,
            'discrepancy' => $discrepancy, 'pending_recovery' => $pendingRecovery > 0, 'approved_recovery' => $approvedRecovery > 0,
            'low_completion' => $lowCompletion, 'invalid' => $invalid, 'drift' => $drift,
            'attention' => $overdue || $unscored || $invalid || $drift || $pendingRecovery > 0 || $discrepancy,
        ];
    }
}
