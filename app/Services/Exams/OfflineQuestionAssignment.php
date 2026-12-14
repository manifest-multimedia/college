<?php

namespace App\Services\Exams;

use App\Models\ExamSession;
use App\Models\ExamSessionQuestion;
use Illuminate\Support\Facades\DB;
use DomainException;

final class OfflineQuestionAssignment
{
    public function sync(int $sessionId, array $assignments): array
    {
        return DB::transaction(function () use ($sessionId, $assignments) {
            $session = ExamSession::query()->lockForUpdate()->findOrFail($sessionId);
            $exam = $session->exam;
            $incoming = collect($assignments)->map(fn ($row) => [
                'question_id' => (int) $row['question_id'],
                'display_order' => (int) $row['display_order'],
            ])->sortBy('display_order')->values();
            $existing = $session->sessionQuestions()->get()->map(fn ($row) => [
                'question_id' => (int) $row->question_id,
                'display_order' => (int) $row->display_order,
            ])->values();
            if ($existing->isNotEmpty() && $existing->all() === $incoming->all()) {
                return ['questions_assigned' => $existing->count(), 'action' => 'unchanged'];
            }
            if ($existing->isNotEmpty()) {
                throw new DomainException('Incoming assignments conflict with the existing examination paper.');
            }
            $target = (int) $exam->questions_per_session;
            if ($incoming->isEmpty() || ($target > 0 && $incoming->count() !== $target)
                || $incoming->pluck('question_id')->unique()->count() !== $incoming->count()
                || $incoming->pluck('display_order')->all() !== range(1, $incoming->count())) {
                throw new DomainException('Invalid examination question count, IDs or display order.');
            }
            $allowed = $exam->questions()->get()->keyBy('id');
            foreach ($exam->questionSets as $set) {
                $allowed = $allowed->union($set->questions()->get()->keyBy('id'));
            }
            $seen = [];
            foreach ($incoming as $row) {
                $question = $allowed->get($row['question_id']);
                if (! $question) {
                    throw new DomainException('Question does not belong to this examination.');
                }
                $identity = QuestionIdentity::fromText((string) $question->question_text);
                if (isset($seen[$identity])) {
                    throw new DomainException('Duplicate question content in offline paper.');
                }
                $seen[$identity] = true;
            }
            foreach ($exam->questionSets as $set) {
                $quota = (int) $set->pivot->questions_to_pick;
                if ($quota > 0 && $set->questions()->whereIn('id', $incoming->pluck('question_id'))->count() > $quota) {
                    throw new DomainException('Offline paper exceeds question-set quota.');
                }
            }
            if ($session->responses()->whereNotIn('question_id', $incoming->pluck('question_id'))->exists()) {
                throw new DomainException('Offline paper conflicts with recorded responses.');
            }
            $now = now();
            ExamSessionQuestion::insert($incoming->map(fn ($row) => $row + [
                'exam_session_id' => $sessionId, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
            return ['questions_assigned' => $incoming->count(), 'action' => 'created'];
        }, 3);
    }
}
