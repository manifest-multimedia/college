<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\Option;
use DomainException;
use Illuminate\Support\Facades\DB;

final class AnswerRecoveryEvidence
{
    public function record(int $sessionId, int $studentId, array $answers): void
    {
        DB::transaction(function () use ($sessionId, $studentId, $answers) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            if ((int) $session->student_id !== $studentId || ! $answers ||
                ! $session->adjusted_completion_time || now()->lt($session->adjusted_completion_time)) {
                throw new DomainException('Recovery evidence is not eligible.');
            }
            $assigned = $session->sessionQuestions()->pluck('question_id')->map(fn ($id) => (int) $id)->all();
            $normalized = [];
            foreach ($answers as $questionId => $optionId) {
                if (! ctype_digit((string) $questionId) || ! in_array((int) $questionId, $assigned, true)
                    || (! is_int($optionId) && ! is_string($optionId)) || ! ctype_digit((string) $optionId)
                    || ! Option::where('question_id', $questionId)->whereKey($optionId)->exists()) {
                    throw new DomainException('Invalid recovery evidence.');
                }
                $normalized[(int) $questionId] = (int) $optionId;
            }
            ksort($normalized);
            $payload = json_encode($normalized, JSON_THROW_ON_ERROR);
            DB::table('exam_answer_recovery_requests')->insertOrIgnore([
                'exam_session_id' => $sessionId,
                'student_id' => $studentId,
                'fingerprint' => hash('sha256', $payload),
                'answers' => $payload,
                'received_at' => now(),
            ]);
        }, 3);
    }
}
