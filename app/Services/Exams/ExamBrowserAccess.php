<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use Illuminate\Http\Request;

final class ExamBrowserAccess
{
    public const GRANT = 'exam_browser_access';

    public function assertSession(Request $request, ExamSession $session, bool $allowRecovery = false): void
    {
        $grant = $request->session()->get(self::GRANT);
        $token = $request->session()->get('exam_session_token');

        abort_unless(is_array($grant)
            && ($allowRecovery || ! ($grant['recovery_only'] ?? false))
            && ($grant['exam_id'] ?? null) === (int) $session->exam_id
            && ($grant['user_id'] ?? null) === (int) $session->student_id
            && is_string($token) && $token !== ''
            && is_string($session->session_token)
            && hash_equals($session->session_token, $token), 403, 'Exam access is no longer valid. Please contact your invigilator.');

        abort_unless(app(RegisteredExamDeviceService::class)->allows($session->exam, $request),
            403, 'This examination is restricted to approved institutional devices.');
    }
}
