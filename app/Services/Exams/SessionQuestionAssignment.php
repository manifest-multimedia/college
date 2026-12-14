<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\ExamSessionQuestion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class SessionQuestionAssignment
{
    public function ensure(ExamSession $session): int
    {
        return DB::transaction(function () use ($session) {
            $locked = ExamSession::query()->lockForUpdate()->findOrFail($session->id);
            // A future completion time with auto-submission disabled is the
            // legacy restoration marker: the candidate may still be writing.
            if ($locked->completed_at && ! ($locked->completed_at->isFuture() && ! $locked->auto_submitted)) {
                return 0;
            }

            $rows = $locked->sessionQuestions()->with('question')->orderBy('display_order')->get();
            $target = (int) $locked->exam->questions_per_session;
            $identities = $rows->map(fn ($row) => QuestionIdentity::fromText((string) $row->question?->question_text));
            if ($rows->contains(fn ($row) => !$row->question) || ($target > 0 && $rows->count() > $target)) {
                Log::error('Exam assignment requires administrator review', ['session_id' => $locked->id]);
                throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'Examination question assignment requires administrator review.');
            }
            if ($identities->unique()->count() !== $rows->count()) {
                Log::warning('Preserving existing duplicate examination question content', ['session_id' => $locked->id]);
            }
            if ($rows->isNotEmpty() && ($target <= 0 || $rows->count() === $target)) {
                return 0;
            }
            $candidates = $locked->exam->generateSessionQuestions(true, $identities->all(), $rows->pluck('question_id')->all());
            $needed = $target > 0 ? $target - $rows->count() : $candidates->count();
            if ($needed <= 0 || $candidates->count() < $needed) {
                Log::error('Insufficient unique exam questions', ['session_id' => $locked->id, 'needed' => $needed, 'available' => $candidates->count()]);
                throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'Insufficient unique examination questions. Please contact the administrator.');
            }
            $order = (int) $rows->max('display_order');
            $now = now();
            $insert = [];
            foreach ($candidates->take($needed) as $question) {
                $insert[] = ['exam_session_id' => $locked->id, 'question_id' => $question->id, 'display_order' => ++$order, 'created_at' => $now, 'updated_at' => $now];
            }
            ExamSessionQuestion::insert($insert);

            return count($insert);
        }, 3);
    }
}
