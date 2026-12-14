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

    public function save(int $sessionId, int $studentId, array $answers, bool $includeLegacyMetadata = false): int
    {
        return DB::transaction(function () use ($sessionId, $studentId, $answers, $includeLegacyMetadata) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            $this->assertWritable($session, $studentId);
            $valid = $session->sessionQuestions()->pluck('question_id')->map(fn ($id) => (int) $id)->all();
            foreach ($answers as $questionId => $answer) {
                if (! ctype_digit((string) $questionId) || ! in_array((int) $questionId, $valid, true)
                    || ! is_scalar($answer) || ! ctype_digit((string) $answer)) {
                    throw new DomainException('Invalid question or answer in synchronization batch.');
                }
                $option = Option::where('question_id', $questionId)->whereKey($answer)->first();
                if (! $option) {
                    throw new DomainException('Invalid question or answer in synchronization batch.');
                }
                $values = ['selected_option' => $answer];
                if ($includeLegacyMetadata) {
                    $values['option_id'] = $option->id;
                    $values['selected_option_text'] = $option->option_text;
                }
                Response::updateOrCreate([
                    'exam_session_id' => $sessionId,
                    'question_id' => $questionId,
                    'student_id' => $studentId,
                ], $values);
            }
            return count($answers);
        }, 3);
    }
}
