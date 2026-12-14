<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\Option;
use App\Models\Response;
use App\Services\ResultsService;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class AnswerRecoveryDecision
{
    public function decide(int $requestId, array $questionIds, string $reason, bool $approve): void
    {
        $reviewer = Auth::user();
        if (!$reviewer || !$reviewer->hasAnyRole(['System', 'Super Admin'])) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 4000 || ($approve && !$questionIds)) {
            throw new DomainException('A reason and selected answers are required.');
        }

        DB::transaction(function () use ($requestId, $questionIds, $reason, $approve, $reviewer) {
            $request = DB::table('exam_answer_recovery_requests')->where('id', $requestId)->lockForUpdate()->first();
            if (!$request || DB::table('exam_answer_recovery_decisions')->where('request_id', $requestId)->exists()) {
                throw new DomainException('Recovery request is missing or already decided.');
            }
            $session = ExamSession::query()->lockForUpdate()->findOrFail($request->exam_session_id);
            if ((int) $session->student_id !== (int) $request->student_id ||
                !$session->completed_at || $session->completed_at->isFuture()) {
                throw new DomainException('Recovery requires a completed examination session.');
            }
            $evidence = json_decode($request->answers, true, 512, JSON_THROW_ON_ERROR);
            $previousScore = $session->score;
            $approved = [];
            if ($approve) {
                foreach (array_unique($questionIds) as $id) {
                    if (!ctype_digit((string) $id) || !isset($evidence[$id]) ||
                        !$session->sessionQuestions()->where('question_id', $id)->exists() ||
                        !Option::where('question_id', $id)->whereKey($evidence[$id])->exists()) {
                        throw new DomainException('Invalid recovery selection.');
                    }
                    $existing = Response::where('exam_session_id', $session->id)->where('question_id', $id);
                    if ($existing->exists()) {
                        throw new DomainException('Existing response requires separate investigation.');
                    }
                    Response::create(['exam_session_id'=>$session->id, 'student_id'=>$session->student_id,
                        'question_id'=>$id, 'selected_option'=>$evidence[$id]]);
                    $approved[$id] = $evidence[$id];
                }
                $responses = $session->responses()->with('question.options')->get();
                if ($responses->pluck('question_id')->duplicates()->isNotEmpty()) {
                    throw new DomainException('Duplicate historical responses require investigation.');
                }
                $session->update(['score'=>app(ResultsService::class)->calculateOnlineExamScore($session, null, $responses)['correct_answers']]);
            }
            DB::table('exam_answer_recovery_decisions')->insert([
                'request_id'=>$requestId, 'reviewer_id'=>$reviewer->id,
                'decision'=>$approve ? 'approved' : 'rejected', 'reason'=>$reason,
                'approved_answers'=>json_encode($approved, JSON_THROW_ON_ERROR),
                'previous_score'=>$previousScore, 'new_score'=>$session->score, 'decided_at'=>now(),
            ]);
        }, 3);
    }
}
