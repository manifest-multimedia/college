<?php

namespace App\Services\Exams;

use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class QuestionBankQuality
{
    /**
     * Model-level safeguard shared by interactive entry and all import paths.
     * Call inside a transaction for the row lock to serialize concurrent writers.
     */
    public static function assertUnique(Question $question): void
    {
        if ($question->exists && ! $question->isDirty(['question_text', 'question_set_id', 'exam_id'])) {
            return;
        }

        $setId = $question->question_set_id;
        $examId = $setId ? null : $question->exam_id;
        if (! $setId && ! $examId) {
            return;
        }

        if ($setId) {
            DB::table('question_sets')->where('id', $setId)->lockForUpdate()->first();
        } else {
            DB::table('exams')->where('id', $examId)->lockForUpdate()->first();
        }

        $identity = QuestionIdentity::fromText((string) $question->question_text);
        $scope = Question::query();
        if ($setId) {
            $scope->where('question_set_id', $setId);
        } else {
            $scope->where('exam_id', $examId)->whereNull('question_set_id');
        }
        if ($question->exists) {
            $scope->whereKeyNot($question->getKey());
        }

        foreach ($scope->select(['id', 'question_text'])->cursor() as $existing) {
            if (QuestionIdentity::fromText((string) $existing->question_text) === $identity) {
                throw ValidationException::withMessages([
                    'questionText' => 'This question already exists in this question bank (question #'.$existing->id.'). Enter a distinct question instead.',
                ]);
            }
        }
    }

    /** @return array<int, array{ids: array, question_text: string, answer_conflict: bool}> */
    public static function duplicateGroups(int $questionSetId): array
    {
        $groups = [];
        foreach (Question::where('question_set_id', $questionSetId)->with('options')->get() as $question) {
            $groups[QuestionIdentity::fromText((string) $question->question_text)][] = $question;
        }

        $result = [];
        foreach ($groups as $questions) {
            if (count($questions) < 2) {
                continue;
            }
            $keys = array_map(static function (Question $question) {
                return self::correctAnswerFingerprints($question->options->toArray());
            }, $questions);
            $result[] = [
                'ids' => array_map(fn (Question $q) => (int) $q->id, $questions),
                'question_text' => (string) $questions[0]->question_text,
                'answer_conflict' => count(array_unique(array_map('json_encode', $keys))) > 1,
            ];
        }

        return $result;
    }

    /** Inspect existing records and repeated rows before importing. */
    public static function importIssues(int $questionSetId, array $rows): array
    {
        $seen = [];
        foreach (Question::where('question_set_id', $questionSetId)->with('options')->get() as $question) {
            $seen[QuestionIdentity::fromText((string) $question->question_text)] ??= [
                'reference' => 'existing question #'.$question->id,
                'answer' => self::correctAnswerFingerprints($question->options->toArray()),
            ];
        }
        $errors = [];
        foreach ($rows as $index => $row) {
            $text = (string) ($row['question_text'] ?? '');
            $line = (int) ($row['line'] ?? $index + 1);
            if (trim(strip_tags($text)) === '') {
                $errors[] = "Line {$line}: Question text is required.";
                continue;
            }
            $identity = QuestionIdentity::fromText($text);
            $options = $row['options'] ?? [];
            $correctIndex = isset($row['correct_option']) ? (int) $row['correct_option'] : null;
            if ($correctIndex === null && ! collect($options)->contains(fn ($option) => (bool) ($option['is_correct'] ?? false))) {
                $errors[] = "Line {$line}: Select a correct answer.";
                continue;
            }
            $answer = self::correctAnswerFingerprints($options, $correctIndex);
            if (isset($seen[$identity])) {
                $conflict = $seen[$identity]['answer'] !== $answer ? ' The configured correct answer differs; review both answer keys.' : '';
                $errors[] = "Line {$line}: Duplicate of {$seen[$identity]['reference']}.{$conflict}";
            } else {
                $seen[$identity] = ['reference' => 'import line '.$line, 'answer' => $answer];
            }
        }

        return $errors;
    }

    private static function correctAnswerFingerprints(array $options, ?int $correctIndex = null): array
    {
        $values = [];
        foreach ($options as $index => $option) {
            if ($correctIndex === $index || ($correctIndex === null && ($option['is_correct'] ?? false))) {
                $values[] = QuestionIdentity::fromText((string) ($option['text'] ?? $option['option_text'] ?? ''));
            }
        }
        sort($values);

        return $values;
    }
}
