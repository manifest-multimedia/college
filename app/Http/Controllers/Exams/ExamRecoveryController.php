<?php

namespace App\Http\Controllers\Exams;

use App\Http\Controllers\Controller;
use App\Models\ExamSession;
use App\Services\Exams\ExamBrowserAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ExamRecoveryController extends Controller
{
    public function __invoke(Request $request, int $session, ExamBrowserAccess $access)
    {
        $attempt = ExamSession::findOrFail($session);
        $access->assertSession($request, $attempt, allowRecovery: true);
        abort_unless($attempt->started_at && ($attempt->completed_at?->lte(now()) || $attempt->adjusted_completion_time?->lte(now()))
            && ! DB::table('exam_session_resume_requests')->where('exam_session_id', $session)->whereNull('activated_at')->exists(), 409);

        // Deliberately do not render the paper, options or student responses.
        return response()->view('frontend.exam-recovery', [
            'sessionId' => $attempt->id,
            'attemptKey' => $attempt->restored_at?->toIso8601String() ?? 'original',
            'revision' => (int) $attempt->answer_sync_revision,
        ])->header('Cache-Control', 'private, no-store');
    }
}
