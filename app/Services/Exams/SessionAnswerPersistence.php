<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\Option;
use App\Models\Response;
use Illuminate\Support\Facades\DB;
use DomainException;

final class SessionAnswerPersistence
{
    public function assertWritable(ExamSession $session, int $studentId): void
    {
        if ((int) $session->student_id !== $studentId ||
            ($session->completed_at && ! ($session->completed_at->isFuture() && ! $session->auto_submitted)) ||
            ! $session->adjusted_completion_time || now()->gte($session->adjusted_completion_time)) {
            throw new DomainException('Examination session is no longer writable. Contact the examination administrator if answers remain unsaved.');
        }
    }

    public function save(int $sessionId, int $studentId, array $answers, bool $allowClear = false): int
    {
        return DB::transaction(function () use ($sessionId, $studentId, $answers, $allowClear) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            return $this->saveLocked($session, $studentId, $answers, $allowClear);
        }, 3);
    }

    /** The caller must hold this session's row lock inside a transaction. */
    public function saveLocked(ExamSession $session, int $studentId, array $answers, bool $allowClear = false): int
    {
        $this->assertWritable($session, $studentId);
        $valid = $session->sessionQuestions()->whereIn('question_id', array_keys($answers))->pluck('question_id')->map(fn ($id) => (int) $id)->all();
        foreach ($answers as $questionId => $answer) {
            if (! ctype_digit((string) $questionId) || ! in_array((int) $questionId, $valid, true)
                || (! ($allowClear && $answer === null) && (! is_scalar($answer) || ! ctype_digit((string) $answer)))) {
                throw new DomainException('Invalid question or answer in synchronization batch.');
            }
        }
        $optionQuestions = Option::whereIn('id', array_values(array_filter($answers, fn ($answer) => $answer !== null)))
            ->pluck('question_id', 'id');
        foreach ($answers as $questionId => $answer) {
            if ($answer !== null && (int) $optionQuestions->get($answer) !== (int) $questionId) {
                throw new DomainException('Invalid question or answer in synchronization batch.');
            }
        }
        foreach ($answers as $questionId => $answer) {
            if ($answer === null) {
                Response::where('exam_session_id', $session->id)->where('question_id', $questionId)
                    ->where('student_id', $studentId)->delete();
            } else {
                Response::updateOrCreate(['exam_session_id' => $session->id, 'question_id' => $questionId,
                    'student_id' => $studentId], ['selected_option' => $answer]);
            }
        }
        return count($answers);
    }
}
