<?php

namespace App\Services\Exams;

use App\Models\Exam;
use Illuminate\Support\Facades\DB;

final class ExamSubmissionAuditReport
{
    public function inspect(Exam $exam): array
    {
        $receipts = DB::table('exam_submission_receipts as r')
            ->join('exam_sessions as s', 's.id', '=', 'r.exam_session_id')
            ->where('s.exam_id', $exam->id);
        $mismatched = (clone $receipts)->whereExists(fn ($q) => $q->selectRaw('1')
            ->from('exam_submission_discrepancies as d')->whereColumn('d.receipt_id', 'r.id'));
        $latestDiscrepancy = DB::table('exam_submission_discrepancies')->selectRaw('receipt_id, MAX(id) as discrepancy_id')->groupBy('receipt_id');
        $review = (clone $receipts)->leftJoinSub($latestDiscrepancy, 'latest', 'latest.receipt_id', '=', 'r.id')
            ->leftJoin('exam_submission_discrepancies as d', 'd.id', '=', 'latest.discrepancy_id')
            ->where(fn ($q) => $q->whereNotNull('d.id')->orWhere('r.invalid_response_count', '>', 0));
        $unverified = DB::table('exam_sessions as s')->where('s.exam_id', $exam->id)
            ->whereNotNull('s.completed_at')->where('s.completed_at', '<=', now())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('exam_submission_receipts as r')
                ->whereColumn('r.exam_session_id', 's.id')->whereColumn('r.submitted_at', 's.completed_at'));

        return [
            'receipts' => (clone $receipts)->count(),
            'confirmed' => (clone $receipts)->whereNotNull('r.browser_confirmed_at')->count(),
            'unconfirmed' => (clone $receipts)->whereNull('r.browser_confirmed_at')->count(),
            'mismatched' => $mismatched->count(),
            'unverified' => $unverified->count(),
            'review_count' => (clone $review)->count(),
            'issues' => $review->select('r.reference', 'r.exam_session_id', 's.student_id', 'r.submitted_at', 'r.automatic',
                'r.assigned_count', 'r.saved_count', 'r.invalid_response_count', 'd.client_answered_count', 'd.different_count', 'd.received_at')
                ->orderByDesc('r.id')->limit(100)->get(),
        ];
    }
}
