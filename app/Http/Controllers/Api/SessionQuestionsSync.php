<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SessionQuestionsSync extends Controller
{
    /**
     * Sync session questions from offline app to CIS
     * This creates ExamSessionQuestion entries to match CIS's dynamic question assignment
     */
    public function syncSessionQuestions(Request $request)
    {
        $request->validate([
            'session_questions' => 'required|array',
            'session_questions.*.cis_session_id' => 'required|integer',
            'session_questions.*.session_questions' => 'required|array',
            'session_questions.*.session_questions.*.question_id' => 'required|integer',
            'session_questions.*.session_questions.*.display_order' => 'required|integer',
        ]);

        try {
            $synced = [];
            $failed = [];

            foreach ($request->session_questions as $data) {
                try {
                    $result = app(\App\Services\Exams\OfflineQuestionAssignment::class)
                        ->sync($data['cis_session_id'], $data['session_questions']);
                    $synced[] = ['cis_session_id' => $data['cis_session_id']] + $result;
                } catch (\Exception $e) {
                    $failed[] = ['cis_session_id' => $data['cis_session_id'],
                        'error' => $e instanceof \DomainException ? $e->getMessage() : 'Unable to sync examination paper.'];
                    Log::error('Failed to sync session questions', ['session_id' => $data['cis_session_id'], 'error' => $e->getMessage()]);
                }
            }

            Log::info('Session questions sync completed', [
                'synced_count' => count($synced),
                'failed_count' => count($failed),
            ]);

            return response()->json([
                'success' => count($failed) === 0,
                'synced' => $synced,
                'failed' => $failed,
                'summary' => [
                    'total' => count($request->session_questions),
                    'synced' => count($synced),
                    'failed' => count($failed),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error syncing session questions', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error syncing session questions',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}