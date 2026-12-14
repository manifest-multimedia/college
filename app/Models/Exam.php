<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class Exam extends Model
{
    use HasFactory;

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'date' => 'datetime',
        'enable_proctoring' => 'boolean',
        'allowed_device_types' => 'array',
        'results_published_at' => 'datetime',
    ];

    protected $fillable = [
        'result_release_override',
        'result_detail_override',
        'results_published_at',
        'title',
        'description',
        'course_id',
        'user_id',
        'type',
        'type_id',
        'duration',
        'questions_per_session',
        'passing_percentage',
        'clearance_threshold',
        'password',
        'status',
        'device_access_mode',
        'allowed_device_types',
        'slug',
        'start_date',
        'end_date',
    ];

    /**
     * Get the course that owns the exam
     */
    public function course()
    {
        return $this->belongsTo(Subject::class, 'course_id');
    }

    /**
     * Get the human-readable examination title used throughout the Exam Center.
     *
     * Older records may not have a title, so retain the course-based label as a
     * backwards-compatible fallback rather than presenting a blank identifier.
     */
    public function getDisplayTitleAttribute(): string
    {
        if (filled($this->title)) {
            return $this->title;
        }

        return $this->examType?->name
            ?? $this->course?->name
            ?? 'Untitled examination';
    }

    /**
     * Get the exam type associated with the exam
     */
    public function examType()
    {
        return $this->belongsTo(ExamType::class, 'type_id');
    }

    /**
     * Get the academic year associated with the exam
     */
    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the semester associated with the exam
     */
    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    /**
     * Get the exam clearances for this exam
     */
    public function examClearances()
    {
        return $this->morphMany(ExamClearance::class, 'clearable');
    }

    /**
     * Questions associated directly with this exam (backward compatibility).
     */
    public function questions()
    {
        return $this->hasMany(Question::class);
    }

    /**
     * Question sets associated with this exam (new feature).
     */
    public function questionSets()
    {
        return $this->belongsToMany(QuestionSet::class, 'exam_question_set')
            ->withPivot(['shuffle_questions', 'questions_to_pick'])
            ->withTimestamps();
    }

    /**
     * Get all questions for this exam (from both direct questions and question sets).
     */
    public function allQuestions()
    {
        // Get direct questions
        $directQuestions = $this->questions();

        // Get questions from question sets
        $questionSetIds = $this->questionSets()->pluck('question_sets.id');
        $setQuestions = Question::whereIn('question_set_id', $questionSetIds);

        // Union both queries
        return $directQuestions->union($setQuestions);
    }

    /**
     * Calculate total questions count for this exam (from both direct questions and question sets).
     * This respects the 'questions_to_pick' configuration in the pivot table.
     */
    public function getTotalQuestionsCountAttribute()
    {
        $totalQuestions = 0;

        // Add direct questions count (backward compatibility)
        $totalQuestions += $this->questions()->count();

        // Add questions from question sets
        foreach ($this->questionSets as $questionSet) {
            $questionsToPick = $questionSet->pivot->questions_to_pick;
            if ($questionsToPick) {
                $questionsToPick = max(0, $questionsToPick - $existingInSet);
                if ($questionsToPick === 0) {
                    continue;
                }
            }

            if ($questionsToPick && $questionsToPick > 0) {
                // Use the configured number of questions to pick
                $totalQuestions += $questionsToPick;
            } else {
                // If no specific number configured, use all questions from the set
                $totalQuestions += $questionSet->questions()->count();
            }
        }

        return $totalQuestions;
    }

    /**
     * Scope to add questions count from question sets
     */
    public function scopeWithQuestionsCount($query)
    {
        return $query->withCount(['questions', 'questionSets']);
    }

    /**
     * Get dynamic questions for an exam session based on question set configuration.
     */
    public function generateSessionQuestions($shuffle = true, array $excludedIdentities = [], array $existingIds = [])
    {
        $sessionQuestions = collect();
        $seen = array_fill_keys($excludedIdentities, true);
        $identity = fn ($question) => \App\Services\Exams\QuestionIdentity::fromText((string) $question->question_text);
        $unique = function ($questions) use (&$seen, $identity) {
            return $questions->reject(fn ($question) => isset($seen[$identity($question)]))
                ->unique($identity)->values();
        };
        $remember = function ($questions) use (&$seen, $identity) {
            foreach ($questions as $question) {
                $seen[$identity($question)] = true;
            }
        };

        // First, get questions directly assigned to the exam (backward compatibility)
        $directQuestions = $unique($this->questions()->with('options')->get());
        $remember($directQuestions);
        if ($directQuestions->isNotEmpty()) {
            $sessionQuestions = $sessionQuestions->merge($directQuestions);
        }

        // Then, get questions from question sets
        foreach ($this->questionSets as $questionSet) {
            $setQuestions = $questionSet->questions()->with('options')->get();
            $existingInSet = $setQuestions->whereIn('id', $existingIds)->count();
            $setQuestions = $unique($setQuestions);

            // Check if we need to pick a specific number of questions
            $questionsToPick = $questionSet->pivot->questions_to_pick;

            if ($questionsToPick && $questionsToPick < $setQuestions->count()) {
                // Pick random questions from this set
                $setQuestions = $setQuestions->random($questionsToPick);

                // If shuffle is off, restore original order after random pick
                if (! $questionSet->pivot->shuffle_questions) {
                    $setQuestions = $setQuestions->sortBy('id')->values();
                }
            }

            // Shuffle if configured
            if ($questionSet->pivot->shuffle_questions) {
                $setQuestions = $setQuestions->shuffle();
            }

            $remember($setQuestions);
            $sessionQuestions = $sessionQuestions->merge($setQuestions);
        }

        // Shuffling is handled per question set above.
        // No global shuffle here — it would override per-set shuffle_questions=false.

        // CRITICAL FIX: Respect questions_per_session limit to prevent excessive questions
        // This ensures students don't see more questions than configured
        if ($this->questions_per_session && $this->questions_per_session > 0) {
            if ($sessionQuestions->count() > $this->questions_per_session) {
                $sessionQuestions = $sessionQuestions->take($this->questions_per_session);

                Log::info('Limited session questions to configured limit', [
                    'exam_id' => $this->id,
                    'total_available' => $sessionQuestions->count() + ($sessionQuestions->count() - $this->questions_per_session),
                    'questions_per_session' => $this->questions_per_session,
                    'returned_count' => $sessionQuestions->count(),
                ]);
            }
        }

        return $sessionQuestions->values(); // Reset array keys
    }

    /**
     * Sessions for this exam.
     */
    public function sessions()
    {
        return $this->hasMany(ExamSession::class);
    }

    /**
     * Check if the exam has any active sessions (students currently taking the exam).
     * An active session must:
     * 1. Have started (started_at is not null)
     * 2. Not be completed (completed_at is null)
     * 3. Not have expired (current time < adjusted_completion_time)
     *
     * @return bool
     */
    public function hasActiveSession(): bool
    {
        $sessions = $this->sessions()
            ->whereNotNull('started_at')
            ->whereNull('completed_at')
            ->get();

        // Check if any session is truly active (time hasn't expired)
        foreach ($sessions as $session) {
            $adjustedEndTime = $session->adjusted_completion_time;
            if ($adjustedEndTime && now()->lessThan($adjustedEndTime)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the count of active sessions for this exam.
     * Only counts sessions that haven't expired.
     *
     * @return int
     */
    public function getActiveSessionsCountAttribute(): int
    {
        $sessions = $this->sessions()
            ->whereNotNull('started_at')
            ->whereNull('completed_at')
            ->get();

        // Count only sessions where time hasn't expired
        $activeCount = 0;
        foreach ($sessions as $session) {
            $adjustedEndTime = $session->adjusted_completion_time;
            if ($adjustedEndTime && now()->lessThan($adjustedEndTime)) {
                $activeCount++;
            }
        }

        return $activeCount;
    }

    public function proctoringSessions()
    {
        return $this->hasMany(ProctoringSession::class);
    }

    // Exam User
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the route key name for Laravel route model binding.
     *
     * @return string
     */
    public function getRouteKeyName()
    {
        return 'slug';
    }

    /**
     * Dynamically evaluate and update the exam status based on current time and start/end dates.
     * Returns the current (and potentially updated) status.
     *
     * @return string
     */
    public function syncScheduleStatus(): string
    {
        $now = now();
        $newStatus = null;

        // If end_date has passed, status must be completed
        if ($this->end_date && $now->greaterThanOrEqualTo($this->end_date)) {
            if ($this->status !== 'completed') {
                $newStatus = 'completed';
            }
        }
        // If start_date has reached/passed and end_date has not passed
        elseif ($this->start_date && $now->greaterThanOrEqualTo($this->start_date)) {
            if ($this->status === 'upcoming') {
                $newStatus = 'active';
            }
        }

        if ($newStatus) {
            $this->status = $newStatus;
            if ($this->exists) {
                $this->saveQuietly();
            }
        }

        return $this->status;
    }

    /**
     * Perform Model Booting & Listeners
     */
    protected static function booted(): void
    {
        static::retrieved(function (Exam $exam) {
            if ($exam->start_date || $exam->end_date) {
                $exam->syncScheduleStatus();
            }
        });
    }
}
