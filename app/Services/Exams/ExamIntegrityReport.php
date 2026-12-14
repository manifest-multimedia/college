<?php

namespace App\Services\Exams;

use App\Models\Exam;

final class ExamIntegrityReport
{
    public function inspect(Exam $exam): array
    {
        $report = ['sessions' => 0, 'affected' => 0, 'incomplete' => 0, 'duplicates' => 0, 'completed_affected' => 0, 'issues' => []];
        $target = (int) $exam->questions_per_session;
        $exam->sessions()->with('sessionQuestions.question')->chunkById(25, function ($sessions) use (&$report, $target) {
            foreach ($sessions as $session) {
                $report['sessions']++;
                $rows = $session->sessionQuestions;
                $missing = $rows->filter(fn ($row) => !$row->question)->count();
                $valid = $rows->filter(fn ($row) => $row->question);
                $duplicates = $valid->count() - $valid->unique(fn ($row) => QuestionIdentity::fromText((string) $row->question->question_text))->count();
                $deficit = max(0, $target - $rows->count());
                $excess = $target > 0 ? max(0, $rows->count() - $target) : 0;
                $badOrder = $rows->pluck('display_order')->map(fn ($n) => (int) $n)->values()->all() !== ($rows->isEmpty() ? [] : range(1, $rows->count()));
                if (!$deficit && !$excess && !$missing && !$duplicates && !$badOrder && $rows->isNotEmpty()) {
                    continue;
                }
                $completed = $session->completed_at && !$session->completed_at->isFuture();
                $report['affected']++;
                $report['incomplete'] += (int) ($deficit > 0 || $rows->isEmpty());
                $report['duplicates'] += (int) ($duplicates > 0);
                $report['completed_affected'] += (int) $completed;
                $report['issues'][] = [
                    'session_id' => $session->id, 'user_id' => $session->student_id,
                    'assigned' => $rows->count(), 'deficit' => $deficit, 'excess' => $excess,
                    'duplicates' => $duplicates, 'missing' => $missing, 'bad_order' => $badOrder,
                    'completed' => (bool) $completed,
                ];
            }
        });
        return $report;
    }
}
