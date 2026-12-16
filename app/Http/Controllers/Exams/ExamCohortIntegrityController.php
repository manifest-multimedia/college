<?php

namespace App\Http\Controllers\Exams;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Services\Exams\ExamCohortIntegrityReport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ExamCohortIntegrityController extends Controller
{
    private function authorizeExam(Request $request, int $examId): Exam
    {
        // Retrieving an Exam normally invokes the schedule-status observer. An
        // auditor must not change exam status by opening or exporting a report.
        $exam = Exam::withoutEvents(fn () => Exam::findOrFail($examId));
        $user = $request->user();
        abort_unless($user && ((int) $exam->user_id === (int) $user->id || $user->hasAnyRole(['System', 'Super Admin', 'Administrator', 'admin'])), 403);
        return $exam;
    }

    private function filters(Request $request): array
    {
        $input = $request->validate(['filter' => ['nullable', Rule::in(array_keys(ExamCohortIntegrityReport::FILTERS))],
            'search' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1|max:10000']);
        return [$input['filter'] ?? 'all', trim($input['search'] ?? ''), (int) ($input['page'] ?? 1)];
    }

    public function show(Request $request, int $examId, ExamCohortIntegrityReport $scanner)
    {
        $exam = $this->authorizeExam($request, $examId);
        [$filter, $search, $page] = $this->filters($request);
        $report = $scanner->inspect($exam, $filter, $search, $page);
        $report['sessions']->setPath(route('exams.integrity.show', $exam->id))->appends(['filter' => $filter, 'search' => $search]);
        return response()->view('exams.cohort-integrity', compact('exam', 'filter', 'search', 'report'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, int $examId, ExamCohortIntegrityReport $scanner)
    {
        $exam = $this->authorizeExam($request, $examId);
        [$filter, $search] = $this->filters($request);
        $asOf = now();
        return response()->streamDownload(function () use ($exam, $filter, $search, $asOf, $scanner) {
            $stream = fopen('php://output', 'wb');
            fputcsv($stream, ['Scan as of', 'Session ID', 'User ID', 'Student number', 'Candidate', 'State', 'Deadline', 'Submitted at', 'Automatic',
                'Assigned now', 'Valid saved now', 'Score now', 'Receipt reference', 'Receipt saved', 'Receipt assigned', 'Receipt score', 'Browser reported', 'Different answers reported',
                'Pending recovery requests', 'Approved recovery requests', 'Rejected recovery requests', 'Invalid current rows', 'Invalid rows at receipt', 'Receipt anomaly',
                'Unexplained answer differences', 'Unexplained score change', 'Explained recovery additions', 'Missing paper', 'Overdue', 'Unscored', 'No receipt', 'No browser confirmation', 'Below 50%'], ',', '"', '');
            foreach ($scanner->rows($exam, $asOf) as $row) {
                if (! $scanner->matches($row, $filter, $search)) continue;
                $values = [$asOf->toDateTimeString(), $row['session_id'], $row['user_id'], $row['student_number'], $row['student_name'], $row['state'],
                    $row['deadline']?->toDateTimeString(), $row['completed_at']?->toDateTimeString(), (int) $row['automatic'], $row['assigned'], $row['saved'], $row['score'],
                    $row['receipt'], $row['receipt_saved'], $row['receipt_assigned'], $row['receipt_score'], $row['browser_count'], $row['different_count'],
                    $row['pending_count'], $row['approved_count'], $row['rejected_count'], $row['invalid_rows'], $row['receipt_invalid_rows'], (int) $row['bad_receipt'],
                    $row['answer_differences'], (int) $row['score_changed'], $row['explained_additions'], (int) $row['missing_paper'], (int) $row['overdue'], (int) $row['unscored'],
                    (int) $row['unverified'], (int) $row['unconfirmed'], (int) $row['low_completion']];
                fputcsv($stream, array_map(fn ($value) => self::csvSafe($value), $values), ',', '"', '');
            }
            fclose($stream);
        }, 'exam-'.$exam->id.'-integrity-'.$asOf->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private static function csvSafe(mixed $value): mixed
    {
        // User-controlled names/index numbers must not execute spreadsheet formulas.
        return is_string($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value) ? "'".$value : $value;
    }
}
