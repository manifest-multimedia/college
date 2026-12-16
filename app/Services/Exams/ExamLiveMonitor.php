<?php

namespace App\Services\Exams;

use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Compact operational monitoring; the full integrity audit remains on demand. */
final class ExamLiveMonitor
{
    public const FILTERS = ['all'=>'All sessions','attention'=>'Needs attention','active'=>'In progress','stale'=>'Stale heartbeat',
        'pending'=>'Pending changes','unknown'=>'No telemetry','expired'=>'Expired, awaiting submission',
        'submitted'=>'Submitted','waiting'=>'Restoration waiting','not_started'=>'Not started'];

    public function authorizedExam(int $id, ?User $user): Exam
    {
        $exam = Exam::withoutEvents(fn () => Exam::findOrFail($id));
        abort_unless($user && ((int) $exam->user_id === (int) $user->id || $user->hasAnyRole(['System','Super Admin','Administrator','admin'])), 403);
        return $exam;
    }

    public function inspect(Exam $exam, string $filter = 'all', string $search = '', int $page = 1): array
    {
        $now = now();
        $counts = array_fill_keys(array_keys(self::FILTERS), 0) + ['verified'=>0,'discrepancy'=>0,'overdue'=>0,'unconfirmed'=>0];
        $items = [];
        $matched = 0;
        $last = 0;
        do {
            $sessions = ExamSession::where('exam_id', $exam->id)->where('id', '>', $last)->orderBy('id')->limit(200)
                ->get(['id','exam_id','student_id','started_at','completed_at','score','auto_submitted','extra_time_minutes','resume_deadline_at',
                    'resume_base_extra_minutes','restored_at','session_token','answer_sync_revision','last_answer_sync_at','last_activity']);
            if ($sessions->isEmpty()) break;
            $last = $sessions->last()->id;
            $ids = $sessions->pluck('id');
            $userIds = $sessions->pluck('student_id')->unique();
            $users = DB::table('users')->whereIn('id', $userIds)->get(['id','name'])->keyBy('id');
            $numbers = DB::table('students')->whereIn('user_id', $userIds)->get(['user_id','student_id'])->groupBy('user_id');
            $progress = DB::table('exam_live_progress')->whereIn('exam_session_id', $ids)->get()->keyBy('exam_session_id');
            $assigned = DB::table('exam_session_questions')->whereIn('exam_session_id', $ids)
                ->groupBy('exam_session_id')->selectRaw('exam_session_id, COUNT(DISTINCT question_id) AS total')->pluck('total','exam_session_id');
            // Aggregate on the server. Never load answer text, option choices,
            // receipt snapshots or proctoring/device information into the UI.
            $saved = DB::table('responses as r')
                ->join('exam_sessions as s', fn ($join) => $join->on('s.id','=','r.exam_session_id')->on('s.student_id','=','r.student_id'))
                ->join('exam_session_questions as q', fn ($join) => $join->on('q.exam_session_id','=','r.exam_session_id')->on('q.question_id','=','r.question_id'))
                ->whereIn('r.exam_session_id', $ids)->whereNotNull('r.selected_option')->where('r.selected_option','<>','')
                ->groupBy('r.exam_session_id')->selectRaw('r.exam_session_id, COUNT(DISTINCT r.question_id) AS total')->pluck('total','exam_session_id');
            $waiting = DB::table('exam_session_resume_requests')->whereIn('exam_session_id', $ids)->whereNull('activated_at')->pluck('exam_session_id')->flip();
            $receipts = DB::table('exam_submission_receipts as r')->join('exam_sessions as s','s.id','=','r.exam_session_id')
                ->whereIn('r.exam_session_id', $ids)->whereColumn('r.submitted_at','s.completed_at')->orderByDesc('r.id')
                ->get(['r.id','r.exam_session_id','r.reference','r.browser_confirmed_at','r.saved_count','r.assigned_count','r.invalid_response_count'])->groupBy('exam_session_id');
            $discrepancies = DB::table('exam_submission_discrepancies')->whereIn('receipt_id', $receipts->flatten(1)->pluck('id'))
                ->distinct()->pluck('receipt_id')->flip();
            foreach ($sessions as $session) {
                $session->setRelation('exam', $exam);
                $numberRows = $numbers->get($session->student_id, collect());
                $row = $this->row($session, $now, (int) $assigned->get($session->id, 0), (int) $saved->get($session->id, 0),
                    $progress->get($session->id), $waiting->has($session->id), $receipts->get($session->id, collect()), $discrepancies,
                    $users->get($session->student_id)?->name ?? 'Unknown candidate', $numberRows->count() === 1 ? $numberRows->first()->student_id : '');
                $counts['all']++;
                $counts[$row['state']]++;
                foreach (['attention','stale','pending','unknown','verified','discrepancy','overdue','unconfirmed'] as $key) $counts[$key] += (int) $row[$key];
                if ($filter !== 'all' && $row['state'] !== $filter && ! ($row[$filter] ?? false)) continue;
                if ($search !== '' && ! str_contains(mb_strtolower(implode(' ', [$row['name'],$row['number'],$row['session_id'],$row['user_id']])), mb_strtolower($search))) continue;
                $matched++;
                if ($matched > ($page - 1) * 25 && count($items) < 25) $items[] = $row;
            }
        } while ($sessions->count() === 200);

        return ['counts'=>$counts,'as_of'=>$now,'sessions'=>new LengthAwarePaginator($items,$matched,25,$page)];
    }

    private function row(ExamSession $session, Carbon $now, int $assigned, int $saved, ?object $progress, bool $waiting, $receipts, $discrepancies, string $name, string $number): array
    {
        $completed = $session->completed_at && $session->completed_at->lte($now);
        $deadline = $session->started_at && ! $completed ? $session->adjusted_completion_time : null;
        $state = match (true) {
            $waiting => 'waiting', (bool) $completed => 'submitted', ! $session->started_at => 'not_started',
            $deadline && $deadline->lte($now) => 'expired', default => 'active',
        };
        $open = in_array($state, ['active','expired'], true);
        // A new login or restored attempt must never inherit old browser data.
        if (! $open || ! $progress || ! hash_equals($progress->attempt_hash, ExamLiveProgress::attemptHash($session))) $progress = null;
        $seen = $progress ? Carbon::parse($progress->received_at) : null;
        $stale = $open && $seen && $seen->lte($now->copy()->subMinutes(3));
        $fresh = $open && $seen && ! $stale;
        $unknown = $open && ! $seen;
        $pending = $fresh && ((int) $progress->pending_count > 0 || (int) $progress->answered_count > $saved
            || in_array($progress->sync_status,['error','blocked','offline'],true));
        $storageWarning = $fresh && (bool) $progress->storage_unavailable;
        $revisionMismatch = $fresh && (int) $progress->revision !== (int) $session->answer_sync_revision;
        $nearDeadline = $deadline && $deadline->lte($now->copy()->addMinutes(2));
        // A brief in-flight batch or revision change is normal. Escalate when
        // saving failed, the browser claims it is synced, or time is running out.
        $syncRisk = ($pending || $revisionMismatch) && ($nearDeadline || in_array($progress?->sync_status,['error','blocked','offline','synced'],true));
        $overdue = $state === 'expired' && $deadline->copy()->addMinutes(2)->lte($now);
        $receipt = $state === 'submitted' ? $receipts->first() : null;
        $discrepancy = $receipt && $receipts->contains(fn ($r) => $discrepancies->has($r->id));
        $receiptAnomaly = $receipt && ($receipts->count() !== 1 || (int) $receipt->invalid_response_count > 0);
        $verified = $receipt && ! $receiptAnomaly && $receipt->browser_confirmed_at && ! $discrepancy;
        $unconfirmed = $state === 'submitted' && ! $verified;
        $unscored = $state === 'submitted' && $session->score === null;
        $lastSync = $session->last_answer_sync_at;
        if ($session->restored_at && $lastSync && $lastSync->lt($session->restored_at)) $lastSync = null;
        return [
            'session_id'=>$session->id,'user_id'=>$session->student_id,'name'=>$name,'number'=>$number,'state'=>$state,
            'deadline'=>$deadline,'completed_at'=>$state === 'submitted' ? $session->completed_at : null,'automatic'=>$state === 'submitted' && $session->auto_submitted,
            'assigned'=>$assigned,'saved'=>$saved,'last_sync'=>$lastSync,'last_activity'=>$session->last_activity,'server_revision'=>(int) $session->answer_sync_revision,
            'seen'=>$seen,'browser_answered'=>$progress?->answered_count,'browser_pending'=>$progress?->pending_count,'browser_revision'=>$progress?->revision,
            'sync_status'=>$progress?->sync_status,'stale'=>(bool) $stale,'unknown'=>$unknown,'pending'=>(bool) $pending,
            'storage_warning'=>(bool) $storageWarning,'revision_mismatch'=>(bool) $revisionMismatch,'overdue'=>$overdue,
            'receipt'=>$receipt?->reference,'receipt_saved'=>$receipt?->saved_count,'receipt_assigned'=>$receipt?->assigned_count,
            'verified'=>(bool) $verified,'unconfirmed'=>$unconfirmed,'discrepancy'=>(bool) $discrepancy,'receipt_anomaly'=>(bool) $receiptAnomaly,'unscored'=>$unscored,
            'attention'=>(bool) ($stale || $syncRisk || $storageWarning || $overdue || $discrepancy || $receiptAnomaly || $unscored || ($open && !$assigned)),
        ];
    }
}
