<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Advisory browser telemetry only; never writes responses, timers or grades. */
final class ExamLiveProgress
{
    public static function attemptHash(ExamSession $session): string
    {
        return hash('sha256', json_encode([$session->session_token, $session->restored_at?->toIso8601String(), $session->started_at?->toIso8601String()], JSON_THROW_ON_ERROR));
    }

    public function record(Request $request, ExamSession $session): void
    {
        // The legacy public timer stays read-only. Only a current browser grant
        // may report advisory progress, and completed/recovery attempts cannot.
        if (! app(ExamBrowserAccess::class)->matchesGrant($request, $session)
            || ! $session->started_at || ($session->completed_at && $session->completed_at->lte(now()))) return;

        $progress = $request->input('progress');
        if (! is_array($progress)) return;
        $validator = Validator::make($progress, [
            'answered_count' => 'required|integer|min:0|max:5000',
            'pending_count' => 'required|integer|min:0|max:5000',
            'revision' => 'required|integer|min:0|max:2147483647',
            'sync_status' => ['required', Rule::in(['synced','syncing','pending','error','offline','blocked'])],
            'storage_unavailable' => 'required|boolean',
        ]);
        if ($validator->fails()) return;
        if (! app(RegisteredExamDeviceService::class)->allows($session->exam, $request, touch: false)) return;
        $data = $validator->validated();
        // Exactly one small indexed upsert per existing heartbeat; no answer
        // contents, device identifiers, session tokens or event history stored.
        DB::table('exam_live_progress')->upsert([[
            'exam_session_id' => $session->id,
            'attempt_hash' => self::attemptHash($session),
            'received_at' => now(),
            'answered_count' => (int) $data['answered_count'],
            'pending_count' => (int) $data['pending_count'],
            'revision' => (int) $data['revision'],
            'sync_status' => $data['sync_status'],
            'storage_unavailable' => (bool) $data['storage_unavailable'],
        ]], ['exam_session_id'], ['attempt_hash','received_at','answered_count','pending_count','revision','sync_status','storage_unavailable']);
    }
}
