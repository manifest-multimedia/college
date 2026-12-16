<?php

namespace App\Http\Controllers\Exams;

use App\Http\Controllers\Controller;
use App\Services\Exams\ExamLiveMonitor;
use Illuminate\Http\Request;

final class ExamLiveMonitorController extends Controller
{
    public function __invoke(Request $request, int $examId, ExamLiveMonitor $monitor)
    {
        $exam = $monitor->authorizedExam($examId, $request->user());
        return response()->view('exams.live-monitor', compact('exam'))->header('Cache-Control', 'private, no-store');
    }
}
