<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Models\ExamSession;
use App\Services\ResultsService;
use Illuminate\Support\Facades\DB;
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

        // Reconcile sessions even when a model retrieval already closed the exam.
        ExamSession::whereNull('completed_at')
            ->whereHas('exam', fn ($query) => $query->where('status', 'completed'))
            ->select('id')->chunkById(100, function ($sessions) use ($now) {
                foreach ($sessions as $session) {
                    DB::transaction(function () use ($session, $now) {
                        $locked = ExamSession::query()->lockForUpdate()->find($session->id);
                        if (! $locked || $locked->completed_at || ! $locked->adjusted_completion_time
                            || $now->lt($locked->adjusted_completion_time)) {
                            return;
                        }
                        $locked->update([
                            'completed_at' => $now,
                            'auto_submitted' => true,
                            'score' => app(ResultsService::class)->calculateOnlineExamScore($locked)['correct_answers'],
                        ]);
                    }, 3);
                }
            });

        if ($updatedCount > 0) {
            $this->info("Updated {$updatedCount} exam(s).");
        } else {
            $this->info('No exam status updates required.');
        }

        return Command::SUCCESS;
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

        return 'upcoming';
    }
}
