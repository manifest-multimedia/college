<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Services\Exams\ExamIntegrityReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MonitorExamIntegrity extends Command
{
    protected $signature = 'exams:monitor-integrity {--exam-id= : Scan a specific exam, including completed exams}';
    protected $description = 'Read-only examination assignment integrity monitoring';

    public function handle(ExamIntegrityReport $scanner): int
    {
        $query = Exam::query();
        if ($id = $this->option('exam-id')) {
            $query->whereKey($id);
        } else {
            $query->where('status', 'active');
        }

        $scanned = 0;
        $affected = 0;
        $failed = 0;
        // Avoid the Exam retrieved listener, which can write schedule status.
        Exam::withoutEvents(function () use ($query, $scanner, &$scanned, &$affected, &$failed) {
            $query->chunkById(10, function ($exams) use ($scanner, &$scanned, &$affected, &$failed) {
                foreach ($exams as $exam) {
                    try {
                        $report = $scanner->inspect($exam);
                        $scanned++;
                        $affected += $report['affected'];
                        $key = 'exam-integrity:v1:'.$exam->id;
                        $fingerprint = hash('sha256', json_encode($report['issues'], JSON_THROW_ON_ERROR));
                        if ($report['affected'] > 0) {
                            if (Cache::get($key) !== $fingerprint) {
                                Log::warning('Examination integrity incident', [
                                    'exam_id' => $exam->id,
                                    'affected_sessions' => $report['affected'],
                                    'incomplete_sessions' => $report['incomplete'],
                                    'duplicate_sessions' => $report['duplicates'],
                                    'completed_affected' => $report['completed_affected'],
                                    'session_ids' => array_column($report['issues'], 'session_id'),
                                ]);
                                Cache::put($key, $fingerprint, now()->addDay());
                            }
                            $this->warn("Exam #{$exam->id}: {$report['affected']} affected sessions.");
                        } elseif (Cache::has($key)) {
                            Log::info('Examination integrity incident cleared', ['exam_id' => $exam->id]);
                            Cache::forget($key);
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::error('Examination integrity scan failed', ['exam_id' => $exam->id, 'error' => $e->getMessage()]);
                        $this->error("Exam #{$exam->id}: scan failed.");
                    }
                }
            });
        });

        $this->info("Scanned {$scanned} exams; {$affected} affected sessions; {$failed} scan failures.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
