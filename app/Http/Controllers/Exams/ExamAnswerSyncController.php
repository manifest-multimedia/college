<?php

namespace App\Http\Controllers\Exams;

use App\Http\Controllers\Controller;
use App\Models\ExamSession;
use App\Models\Response;
use App\Services\Exams\ExamBrowserAccess;
use App\Services\Exams\SessionAnswerPersistence;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ExamAnswerSyncController extends Controller
{
    public function __invoke(Request $request, int $session, ExamBrowserAccess $access, SessionAnswerPersistence $persistence): JsonResponse
    {
        $data = $request->validate([
            'revision' => 'required|integer|min:1|max:2147483647',
            'answers' => 'required|array|min:1|max:500',
            'answers.*' => 'nullable|integer|min:1',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $session, $access, $persistence, $data) {
                $locked = ExamSession::query()->lockForUpdate()->findOrFail($session);
                $access->assertSession($request, $locked);
                $answers = $data['answers'];
                foreach ($answers as $questionId => $optionId) {
                    if (! ctype_digit((string) $questionId) || (int) $questionId < 1 || (string) (int) $questionId !== (string) $questionId) {
                        throw new DomainException('Invalid question in synchronization batch.');
                    }
                    $answers[$questionId] = $optionId === null ? null : (int) $optionId;
                }
                ksort($answers, SORT_NUMERIC);
                $hash = hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR));
                $revision = (int) $data['revision'];
                $current = (int) $locked->answer_sync_revision;

                // A lost acknowledgement can be replayed without writing again.
                // No different or older batch may overwrite a newer receipt.
                if ($revision === $current && $locked->answer_sync_hash === $hash) {
                    // A receipt is only valid while its acknowledged values still match.
                    $actual = Response::where('exam_session_id', $locked->id)
                        ->where('student_id', $locked->student_id)
                        ->whereIn('question_id', array_keys($answers))->pluck('selected_option', 'question_id');
                    foreach ($answers as $questionId => $optionId) {
                        $value = $actual->get($questionId);
                        if (($value === null ? null : (int) $value) !== $optionId) {
                            throw new DomainException('Acknowledged responses changed. Contact your invigilator.');
                        }
                    }
                } elseif ($revision === $current + 1) {
                    $persistence->saveLocked($locked, (int) $locked->student_id, $answers, allowClear: true);
                    $locked->forceFill(['answer_sync_revision' => $revision, 'answer_sync_hash' => $hash, 'last_activity' => now(), 'last_answer_sync_at' => now()])->save();
                } else {
                    throw new DomainException('Response synchronization conflict. Keep this page open and contact your invigilator.');
                }

                $savedCount = Response::query()
                    ->where('exam_session_id', $locked->id)
                    ->where('student_id', $locked->student_id)
                    ->whereIn('question_id', $locked->sessionQuestions()->select('question_id')->reorder())
                    ->whereNotNull('selected_option')
                    ->distinct()->count('question_id');

                return ['success' => true, 'revision' => $revision, 'synced_count' => count($answers),
                    'saved_count' => $savedCount, 'last_synced_at' => now()->toIso8601String()];
            }, 3);

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409)
                ->header('Cache-Control', 'private, no-store');
        }
    }
}
