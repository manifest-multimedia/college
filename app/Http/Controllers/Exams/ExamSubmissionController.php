<?php

namespace App\Http\Controllers\Exams;

use App\Http\Controllers\Controller;
use App\Services\Exams\ExamSubmission;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ExamSubmissionController extends Controller
{
    public function __invoke(Request $request, int $session, ExamSubmission $submission): JsonResponse
    {
        $data = $request->validate([
            'revision' => 'required|integer|min:0|max:2147483646',
            'automatic' => 'sometimes|boolean',
            'snapshot' => 'required|array|min:1|max:2000',
            'snapshot.*' => 'nullable|integer|min:1',
            'changes' => 'present|array|max:2000',
            'changes.*' => 'nullable|integer|min:1',
        ]);

        try {
            $receipt = $submission->submit($session, $request, (int) $data['revision'], $data['snapshot'], $data['changes'], (bool) ($data['automatic'] ?? false));
            if (! $receipt['success']) return response()->json($receipt, 409)->header('Cache-Control', 'private, no-store');
            $message = "Examination submitted. Server-saved answers: {$receipt['saved_count']}. Receipt: {$receipt['reference']}.";
            if ($receipt['review_required']) $message .= ' A response discrepancy has been recorded. Please contact your examination administrator.';
            $request->session()->flash('message', $message);
            return response()->json($receipt)->header('Cache-Control', 'private, no-store');
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(),
                'code' => $e->getCode() === ExamSubmission::NOT_EXPIRED ? 'exam_not_expired' : 'submission_conflict'], 409)->header('Cache-Control', 'private, no-store');
        }
    }
}
