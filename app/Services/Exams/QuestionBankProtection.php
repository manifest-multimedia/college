<?php

namespace App\Services\Exams;

use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class QuestionBankProtection
{
    public static function assertScopeMutable($examId, $setId): void
    {
        $active = DB::table('exams')->where(function ($q) {
            $q->where('status', 'active')->orWhere(function ($q) {
                $q->where('start_date', '<=', now())->where(function ($q) {
                    $q->whereNull('end_date')->orWhere('end_date', '>', now());
                })->where('status', 'upcoming');
            });
        })->where(function ($q) use ($examId, $setId) {
            $q->where('id', $examId ?? 0);
            if ($setId) {
                $q->orWhereIn('id', DB::table('exam_question_set')->where('question_set_id', $setId)->select('exam_id'));
            }
        })->exists();
        if ($active) {
            throw new HttpException(409, 'Question bank is locked for an ongoing examination.');
        }
    }

    public static function assertQuestionMutable(Question $question): void
    {
        if ($question->exists && ($question->sessionAssignments()->exists() || $question->responses()->exists())) {
            throw new HttpException(409, 'This question has examination history. Create a copy instead of changing it.');
        }
        self::assertScopeMutable($question->getOriginal('exam_id'), $question->getOriginal('question_set_id'));
        self::assertScopeMutable($question->exam_id, $question->question_set_id);
    }

    public static function assertIdsMutable(array $ids): void
    {
        Question::whereIn('id', $ids)->each(fn ($question) => self::assertQuestionMutable($question));
    }
}
