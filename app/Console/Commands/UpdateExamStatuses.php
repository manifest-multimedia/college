<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Models\ExamSession;
use App\Services\Exams\ExamSubmission;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Console\Command;

class UpdateExamStatuses extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'exams:update-statuses';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically update exam statuses based on dates and active sessions';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $now = Carbon::now();
        $updatedCount = 0;

        // Get all exams that aren't already completed
        $exams = Exam::withoutEvents(fn () => Exam::where('status', '!=', 'completed')->get());

        foreach ($exams as $exam) {
            $oldStatus = $exam->status;
            $newStatus = $this->determineStatus($exam, $now);

            if ($oldStatus !== $newStatus) {
                $exam->status = $newStatus;
                $exam->save();
                $updatedCount++;
                
                $this->info("Exam #{$exam->id} ({$exam->title}): {$oldStatus} → {$newStatus}");


            }
        }

        // Finalize individual expired sessions independently of the exam closing time.
        $failed = 0;
        ExamSession::whereNull('completed_at')
            ->whereNotNull('started_at')
            ->whereHas('exam', fn ($query) => $query->whereIn('status', ['active', 'completed']))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('exam_session_resume_requests')
                ->whereColumn('exam_session_id', 'exam_sessions.id')->whereNull('activated_at'))
            ->chunkById(100, function ($sessions) use (&$failed, $now) {
                Exam::withoutEvents(fn () => $sessions->load('exam'));
                foreach ($sessions as $session) {
                    // Do not acquire row locks on candidates who still have time.
                    $deadline = $session->adjusted_completion_time;
                    if (! $deadline || $now->lt($deadline)) continue;
                    try {
                        app(ExamSubmission::class)->expire($session->id);
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::error('Expired exam session could not be finalized', ['exam_session_id' => $session->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        if ($updatedCount > 0) {
            $this->info("Updated {$updatedCount} exam(s).");
        } else {
            $this->info('No exam status updates required.');
        }

        if ($failed) $this->error("{$failed} examination session(s) require finalization retry.");
        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Determine the correct status for an exam based on dates and active sessions.
     *
     * @param \App\Models\Exam $exam
     * @param \Carbon\Carbon $now
     * @return string
     */
    private function determineStatus(Exam $exam, Carbon $now): string
    {
        // If exam end date has passed, it's completed (regardless of active sessions)
        if ($exam->end_date && $now->greaterThanOrEqualTo($exam->end_date)) {
            return 'completed';
        }

        // Check if exam is within the active time window (start_date reached, end_date not passed)
        $isWithinTimeWindow = $exam->start_date && 
                              $now->greaterThanOrEqualTo($exam->start_date) &&
                              (!$exam->end_date || $now->lessThan($exam->end_date));

        if ($isWithinTimeWindow) {
            return $exam->status === 'active' || $exam->hasSufficientUniqueQuestions() ? 'active' : 'upcoming';
        }

        // An explicitly activated examination without a scheduled start time
        // must remain eligible for per-candidate deadline reconciliation.
        if (! $exam->start_date && $exam->status === 'active') {
            return 'active';
        }

        return 'upcoming';
    }
}
