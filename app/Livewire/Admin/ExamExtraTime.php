<?php

namespace App\Livewire\Admin;

use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;  // Add DB facade import
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithPagination;

class ExamExtraTime extends Component
{
    use AuthorizesRequests, WithPagination;

    protected $paginationTheme = 'bootstrap';

    // Properties for filtering and selection
    public $exam_id = null;

    public $search = '';

    public $extraTimeMinutes = 20; // Default of 20 minutes

    public $applyToAll = false;

    public $includeCompletedSessions = false; // Control whether to include completed sessions

    public $sessionStateFilter = 'all'; // 'active', 'completed', 'expired', 'all'

    // Resume session properties
    public $showBulkResumeModal = false;
    
    public $bulkResumeMinutes = 30;
    
    public $bulkResumeReason = '';
    
    // Individual resume modal properties
    public $showIndividualResumeModal = false;
    
    public $resumingSessionId = null;
    
    public $individualResumeMinutes = 30;
    
    public $individualResumeReason = '';

    // Store multiple found students
    public $foundStudents = [];

    public $foundUserIds = [];

    public $processingSearch = false;

    // Properties for tracking success/error messages
    public $successMessage = '';

    public $errorMessage = '';

    // For selections
    public $selectedSessions = [];

    public $perPage = 10;

    // Modal related properties
    public $showViewModal = false;

    public $viewingSession = null;

    // New properties for session restoration feature
    public $restoreSession = false;

    public $restoreMinutes = 30;

    public $restoreReason = '';

    // New properties for extra time management
    public $modifyExtraTime = false;

    public $newExtraTimeValue = 0;

    // Rules for validation
    protected $rules = [
        'extraTimeMinutes' => 'required|integer|min:-60|max:60',
        'selectedSessions' => 'required_if:applyToAll,false',
        'exam_id' => 'required',
        'bulkResumeMinutes' => 'required|integer|min:5|max:120',
        'bulkResumeReason' => 'required|string|min:5',
        'individualResumeMinutes' => 'required|integer|min:5|max:120',
        'individualResumeReason' => 'required|string|min:5',
    ];

    protected $messages = [
        'selectedSessions.required_if' => 'Please select at least one exam session',
        'extraTimeMinutes.min' => 'Time adjustment cannot be less than -60 minutes',
        'extraTimeMinutes.max' => 'Time adjustment cannot exceed 60 minutes',
        'bulkResumeMinutes.required' => 'Please specify resume time in minutes',
        'bulkResumeMinutes.min' => 'Resume time must be at least 5 minutes',
        'bulkResumeMinutes.max' => 'Resume time cannot exceed 120 minutes',
        'bulkResumeReason.required' => 'Please provide a reason for resuming sessions',
        'bulkResumeReason.min' => 'Reason must be at least 5 characters',
        'individualResumeMinutes.required' => 'Please specify resume time in minutes',
        'individualResumeMinutes.min' => 'Resume time must be at least 5 minutes',
        'individualResumeMinutes.max' => 'Resume time cannot exceed 120 minutes',
        'individualResumeReason.required' => 'Please provide a reason for resuming this session',
        'individualResumeReason.min' => 'Reason must be at least 5 characters',
    ];

    public function mount()
    {
        // Ensure only authorized users can access this component
        $allowedRoles = ['System', 'Administrator', 'Super Admin', 'Lecturer'];

        if (! Auth::user() || ! Auth::user()->hasAnyRole($allowedRoles)) {
            Log::warning('Unauthorized access attempt to ExamExtraTime component', [
                'user_id' => Auth::id(),
                'ip' => request()->ip(),
            ]);

            abort(403, 'You do not have permission to access this page.');
        }
    }

    public function updated($field)
    {
        $this->validateOnly($field);

        // Clear messages when fields change
        $this->successMessage = '';
        $this->errorMessage = '';

        if ($field === 'exam_id') {
            // Reset sessions data when exam changes
            $this->resetSessions();
        }

        if ($field === 'applyToAll') {
            // Reset selected sessions when apply to all changes
            $this->selectedSessions = [];
        }
        
        if ($field === 'sessionStateFilter') {
            // Reset selected sessions when filter changes
            $this->selectedSessions = [];
            $this->resetPage();
        }
    }

    public function updatedSearch()
    {
        $this->resetPage();
        // Clear previous found students when search is updated
        if (strlen($this->search) >= 3) {
            $this->processMultipleStudentIds();
        } else {
            $this->foundStudents = [];
            $this->foundUserIds = [];
        }
    }

    public function updatedPerPage()
    {
        $this->resetPage();
    }

    public function processMultipleStudentIds()
    {
        $this->processingSearch = true;
        $this->foundStudents = [];
        $this->foundUserIds = [];

        // Split the search input by newlines and spaces
        $studentIdList = preg_split('/[\s,]+/', $this->search);
        $studentIdList = array_filter($studentIdList); // Remove empty entries

        if (count($studentIdList) > 0) {
            foreach ($studentIdList as $studentId) {
                $studentId = trim($studentId);
                if (strlen($studentId) >= 3) {
                    $this->findStudentByCollegeId($studentId);
                }
            }
        }

        $this->processingSearch = false;
    }

    public function resetSessions()
    {
        $this->selectedSessions = [];
        $this->search = '';
        $this->foundStudents = [];
        $this->foundUserIds = [];
        $this->resetPage();
    }

    public function getExamSessionsProperty()
    {
        if (! $this->exam_id) {
            return collect();
        }

        // Get the exam to access its duration
        $exam = Exam::find($this->exam_id);
        if (!$exam) {
            return collect();
        }

        $query = ExamSession::where('exam_id', $this->exam_id);

        // Apply search filter if we have found user IDs
        if (! empty($this->foundUserIds)) {
            $query->whereIn('student_id', $this->foundUserIds);
        } elseif ($this->search && strlen($this->search) >= 3) {
            // Fallback to direct search in user accounts if no students explicitly found
            $query->whereHas('student', function ($q) {
                $q->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('email', 'like', '%'.$this->search.'%');
            });
        }

        // Get sessions with student and exam info
        $sessions = $query->with(['student', 'exam.course'])
            ->orderBy('started_at', 'desc')
            ->orderByDesc('id')
            ->get();

        // Apply session state filtering after fetching
        // This is more reliable than complex raw SQL queries
        $now = now();
        $filteredSessions = $sessions->filter(function($session) use ($now, $exam) {
            $status = $this->getSessionStatus($session);
            
            switch ($this->sessionStateFilter) {
                case 'active':
                    return $status === 'active';
                case 'completed':
                    return $status === 'completed';
                case 'expired':
                    return $status === 'expired';
                case 'all':
                default:
                    return true;
            }
        });

        // Manually paginate the filtered collection
        $perPage = max(1, (int) $this->perPage);
        $page = max(1, min((int) $this->getPage(), (int) ceil($filteredSessions->count() / $perPage)));
        $offset = ($page - 1) * $perPage;
        
        $paginatedItems = $filteredSessions->slice($offset, $perPage)->values();
        
        return new LengthAwarePaginator(
            $paginatedItems,
            $filteredSessions->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page']
        );
    }

    public function addExtraTime()
    {
        // Clear previous messages
        $this->successMessage = '';
        $this->errorMessage = '';

        // Validate exam_id is selected
        if (!$this->exam_id) {
            $this->errorMessage = 'Please select an exam first.';
            return;
        }

        // Validate extra time minutes
        if ($this->extraTimeMinutes < -60 || $this->extraTimeMinutes > 60) {
            $this->errorMessage = 'Time adjustment must be between -60 and 60 minutes.';
            return;
        }

        // If not applying to all, validate that sessions are selected
        if (!$this->applyToAll && empty($this->selectedSessions)) {
            $this->errorMessage = 'Please select at least one exam session or enable "Apply to all active sessions".';
            return;
        }

        try {
            $sessionsUpdated = 0;
            $now = Carbon::now();

            if ($this->applyToAll) {
                // Build query for all sessions for this exam
                $query = ExamSession::where('exam_id', $this->exam_id);

                // Filter by found user IDs if we have them
                if (! empty($this->foundUserIds)) {
                    $query->whereIn('student_id', $this->foundUserIds);
                }

                // Only filter by completed_at if we're not including completed sessions
                if (! $this->includeCompletedSessions) {
                    $query->whereNull('completed_at');
                }

                // Apply extra time to filtered sessions
                $sessionsUpdated = $query->update([
                    'extra_time_minutes' => DB::raw('extra_time_minutes + '.$this->extraTimeMinutes),
                    'extra_time_added_by' => Auth::id(),
                    'extra_time_added_at' => $now,
                ]);
            } else {
                // Apply extra time to selected sessions only
                if (empty($this->selectedSessions)) {
                    $this->errorMessage = 'Please select at least one exam session';

                    return;
                }

                $sessionsUpdated = ExamSession::whereIn('id', $this->selectedSessions)
                    ->update([
                        'extra_time_minutes' => DB::raw('extra_time_minutes + '.$this->extraTimeMinutes),
                        'extra_time_added_by' => Auth::id(),
                        'extra_time_added_at' => $now,
                    ]);
            }

            if ($sessionsUpdated > 0) {
                $action = $this->extraTimeMinutes >= 0 ? 'granted' : 'reduced by';
                $minutes = abs($this->extraTimeMinutes);
                $this->successMessage = $sessionsUpdated.' exam session(s) time was '.$action.' '.$minutes.' minute(s)';
                $this->selectedSessions = [];
                $this->extraTimeMinutes = 20; // Reset to default

                // Log the action
                Log::info('Extra time added', [
                    'user_id' => Auth::id(),
                    'exam_id' => $this->exam_id,
                    'minutes_added' => $this->extraTimeMinutes,
                    'sessions_affected' => $sessionsUpdated,
                    'applied_to_all' => $this->applyToAll,
                    'included_completed' => $this->includeCompletedSessions,
                    'student_count' => count($this->foundUserIds),
                ]);
            } else {
                $this->errorMessage = 'No sessions were updated. Please check your selections.';
            }
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred: '.$e->getMessage();
            Log::error('Error adding extra time', [
                'error' => $e->getMessage(),
                'user_id' => Auth::id(),
                'exam_id' => $this->exam_id,
            ]);
        }
    }

    public function toggleSessionSelection($sessionId)
    {
        if (in_array($sessionId, $this->selectedSessions)) {
            $this->selectedSessions = array_diff($this->selectedSessions, [$sessionId]);
        } else {
            $this->selectedSessions[] = $sessionId;
        }
    }

    /**
     * Open the view session modal
     */
    public function viewSession($sessionId)
    {
        try {
            $this->viewingSession = ExamSession::with([
                'student',
                'exam.course',
                'extraTimeAddedBy',
                'responses.question.options',
            ])->findOrFail($sessionId);

            $this->showViewModal = true;

            Log::info('Viewing exam session details', [
                'user_id' => Auth::id(),
                'session_id' => $sessionId,
            ]);
        } catch (\Exception $e) {
            $this->errorMessage = 'Error loading session details: '.$e->getMessage();
            Log::error('Error viewing exam session', [
                'error' => $e->getMessage(),
                'session_id' => $sessionId,
                'user_id' => Auth::id(),
            ]);
        }
    }

    /**
     * Close the view session modal
     */
    public function closeViewModal()
    {
        $this->showViewModal = false;
        $this->viewingSession = null;
    }

    /**
     * Add extra time from the modal view
     */
    public function addExtraTimeFromModal()
    {
        if (! $this->viewingSession) {
            $this->errorMessage = 'Session details not found.';

            return;
        }

        try {
            $now = Carbon::now();
            $sessionId = $this->viewingSession->id;

            // Validate the extra time value
            if ($this->extraTimeMinutes < -60 || $this->extraTimeMinutes > 60) {
                $this->errorMessage = 'Time adjustment must be between -60 and 60 minutes.';

                return;
            }

            // Ensure extra time minutes is an integer
            $extraTimeMinutes = (int) $this->extraTimeMinutes;

            // Update the session with extra time
            $updates = [
                'extra_time_minutes' => DB::raw('extra_time_minutes + '.$extraTimeMinutes),
                'extra_time_added_by' => Auth::id(),
                'extra_time_added_at' => $now,
            ];

            // If adding time to a completed session, we need to set it to allow continuation
            $isCompleted = $this->viewingSession->completed_at && ! Carbon::parse($this->viewingSession->completed_at)->isFuture();

            // Include reactivation info in log for completed sessions
            $isReactivation = false;

            // For completed or expired sessions, update the completion time to allow continuation
            $adjustedTime = $this->viewingSession->adjustedCompletionTime;
            if ($isCompleted || ($adjustedTime && now()->gt($adjustedTime))) {
                // Set the new end time based on current time plus extra time
                $newEndTime = $now->copy()->addMinutes($extraTimeMinutes);
                $updates['completed_at'] = $newEndTime;
                $isReactivation = true;
            }

            // Update the session
            $updated = ExamSession::where('id', $sessionId)->update($updates);

            if ($updated) {
                // Refresh the session data
                $this->viewingSession = ExamSession::with([
                    'student',
                    'exam.course',
                    'extraTimeAddedBy',
                    'responses.question.options',
                ])->find($sessionId);

                $action = $extraTimeMinutes >= 0 ? 'added' : 'reduced by';
                $minutes = abs($extraTimeMinutes);
                $message = 'Successfully '.$action.' '.$minutes.' minute(s) to the exam session.';

                if ($isReactivation) {
                    $message .= ' The session has been reactivated for the student to continue.';
                }

                $this->successMessage = $message;

                // Reset extra time minutes to default
                $this->extraTimeMinutes = 20;

                // Log the action with additional reactivation info
                Log::info('Extra time added from modal', [
                    'user_id' => Auth::id(),
                    'session_id' => $sessionId,
                    'minutes_added' => $extraTimeMinutes,
                    'student_id' => $this->viewingSession->student_id ?? null,
                    'exam_id' => $this->viewingSession->exam_id ?? null,
                    'reactivated' => $isReactivation,
                ]);
            } else {
                $this->errorMessage = 'No changes were made.';
            }
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred: '.$e->getMessage();
            Log::error('Error adding extra time from modal', [
                'error' => $e->getMessage(),
                'session_id' => $this->viewingSession->id ?? null,
                'user_id' => Auth::id(),
            ]);
        }
    }

    /**
     * Toggle the restore session form
     */
    public function toggleRestoreForm()
    {
        $this->restoreSession = ! $this->restoreSession;

        if (! $this->restoreSession) {
            $this->restoreMinutes = 30;
            $this->restoreReason = '';
        }
    }

    /**
     * Restore an expired exam session to allow student login
     */
    public function restoreExamSession()
    {
        if (! $this->viewingSession) {
            $this->errorMessage = 'Session details not found.';

            return;
        }

        $this->validate([
            'restoreMinutes' => 'required|integer|min:5|max:120',
            'restoreReason' => 'required|string|min:5',
        ], [
            'restoreMinutes.required' => 'Please specify restoration time in minutes',
            'restoreMinutes.min' => 'Restoration time must be at least 5 minutes',
            'restoreMinutes.max' => 'Restoration time cannot exceed 120 minutes',
            'restoreReason.required' => 'Please provide a reason for restoring this exam session',
            'restoreReason.min' => 'Reason must be at least 5 characters',
        ]);

        try {
            app(\App\Services\Exams\DeferredExamSessionRestoration::class)
                ->schedule((int) $this->viewingSession->id, (int) $this->restoreMinutes, $this->restoreReason);

            $this->successMessage = 'Restoration approved. The timer starts when the student opens the paper, not while waiting for a computer. The examination closing time still applies.';
            $this->viewingSession = $this->viewingSession->fresh();
            $this->restoreMinutes = 30;
            $this->restoreReason = '';
            $this->restoreSession = false;
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred: '.$e->getMessage();
            Log::error('Error restoring exam session', [
                'error' => $e->getMessage(),
                'session_id' => $this->viewingSession->id ?? null,
                'user_id' => Auth::id(),
            ]);
        }
    }

    /**
     * Find a student by their college ID and get their associated user account
     */
    public function findStudentByCollegeId($studentCollegeId)
    {
        try {
            // Find student by student_id (college ID)
            $student = Student::where('student_id', 'like', '%'.$studentCollegeId.'%')->first();

            if ($student) {
                // Find associated user account by email
                $user = User::where('email', $student->email)->first();

                // Add to found students collection (avoid duplicates)
                $studentData = [
                    'student' => $student,
                    'user' => $user,
                    'has_user_account' => ! is_null($user),
                ];

                // Use student's ID as the key to avoid duplicates
                $this->foundStudents[$student->id] = $studentData;

                // If user account exists, add to the found user IDs for filtering
                if ($user) {
                    if (! in_array($user->id, $this->foundUserIds)) {
                        $this->foundUserIds[] = $user->id;
                    }
                } else {
                    // Log warning that student has no user account
                    Log::warning('Student found but has no associated user account', [
                        'student_id' => $student->id,
                        'student_college_id' => $student->student_id,
                        'email' => $student->email,
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error finding student', [
                'error' => $e->getMessage(),
                'student_id' => $studentCollegeId,
            ]);
        }
    }

    // Remove a student from the found list
    public function removeStudent($studentId)
    {
        if (isset($this->foundStudents[$studentId])) {
            $userId = $this->foundStudents[$studentId]['user']->id ?? null;

            // Remove from foundUserIds array if exists
            if ($userId && in_array($userId, $this->foundUserIds)) {
                $this->foundUserIds = array_diff($this->foundUserIds, [$userId]);
            }

            // Remove from foundStudents array
            unset($this->foundStudents[$studentId]);
        }
    }

    // Select all sessions for found students
    public function selectAllFoundSessions()
    {
        $this->selectedSessions = [];

        if (! empty($this->foundUserIds)) {
            $sessions = ExamSession::where('exam_id', $this->exam_id)
                ->whereIn('student_id', $this->foundUserIds)
                ->pluck('id')
                ->toArray();

            if (! empty($sessions)) {
                $this->selectedSessions = $sessions;
            }
        }
    }

    /**
     * Toggle the extra time modification form
     */
    public function toggleModifyExtraTimeForm()
    {
        $this->modifyExtraTime = ! $this->modifyExtraTime;

        if ($this->modifyExtraTime && $this->viewingSession) {
            // Initialize with current extra time value for editing
            $this->newExtraTimeValue = $this->viewingSession->extra_time_minutes;
        }
    }

    /**
     * Update the extra time for a session (modify existing value)
     */
    public function updateExtraTime()
    {
        if (! $this->viewingSession) {
            $this->errorMessage = 'Session details not found.';

            return;
        }

        $this->validate([
            'newExtraTimeValue' => 'required|integer|min:0|max:120',
        ], [
            'newExtraTimeValue.required' => 'Please specify the new extra time in minutes',
            'newExtraTimeValue.min' => 'Extra time cannot be negative',
            'newExtraTimeValue.max' => 'Extra time cannot exceed 120 minutes',
        ]);

        try {
            $now = Carbon::now();
            $sessionId = $this->viewingSession->id;
            $currentExtraTime = $this->viewingSession->extra_time_minutes;

            // Calculate time difference
            $timeDiff = $this->newExtraTimeValue - $currentExtraTime;

            // Don't proceed if there's no change
            if ($timeDiff == 0) {
                $this->errorMessage = 'No changes were made to the extra time.';

                return;
            }

            // Prepare update data
            $updates = [
                'extra_time_minutes' => $this->newExtraTimeValue,
                'extra_time_added_by' => Auth::id(),
                'extra_time_added_at' => $now,
            ];

            // For expired or completed sessions that are getting more time, reactivate them
            $adjustedTime = $this->viewingSession->adjustedCompletionTime;
            $isExpired = $this->viewingSession->completed_at &&
                        (Carbon::parse($this->viewingSession->completed_at)->isPast() ||
                        ($adjustedTime && Carbon::now()->gt($adjustedTime)));

            $isBeingIncreased = $timeDiff > 0;

            if ($isExpired && $isBeingIncreased) {
                $this->errorMessage = 'Use Resume Session and provide a reason. Expired examination time must start on student entry, not when extra time is edited.';
                return;
            }

            // Update the session with the new extra time
            $updated = ExamSession::where('id', $sessionId)->update($updates);

            if ($updated) {
                // Create appropriate success message
                $action = $timeDiff > 0 ? 'increased by '.$timeDiff : 'reduced by '.abs($timeDiff);

                $this->successMessage = "Extra time successfully {$action} minutes.";

                // Log the action
                Log::info('Extra time modified', [
                    'user_id' => Auth::id(),
                    'session_id' => $sessionId,
                    'previous_time' => $currentExtraTime,
                    'new_time' => $this->newExtraTimeValue,
                    'time_difference' => $timeDiff,
                    'student_id' => $this->viewingSession->student_id ?? null,
                    'exam_id' => $this->viewingSession->exam_id ?? null,
                    'session_reactivated' => $isExpired && $isBeingIncreased,
                ]);

                // Refresh the session data
                $this->viewingSession = ExamSession::with([
                    'student',
                    'exam.course',
                    'extraTimeAddedBy',
                    'responses.question.options',
                ])->find($sessionId);

                // Reset form
                $this->modifyExtraTime = false;
            } else {
                $this->errorMessage = 'Failed to update extra time.';
            }
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred: '.$e->getMessage();
            Log::error('Error updating extra time', [
                'error' => $e->getMessage(),
                'session_id' => $this->viewingSession->id ?? null,
                'user_id' => Auth::id(),
            ]);
        }
    }

    /**
     * Remove all extra time from a session
     */
    public function removeExtraTime()
    {
        if (! $this->viewingSession) {
            $this->errorMessage = 'Session details not found.';

            return;
        }

        try {
            $now = Carbon::now();
            $sessionId = $this->viewingSession->id;
            $currentExtraTime = $this->viewingSession->extra_time_minutes;

            if ($currentExtraTime <= 0) {
                $this->errorMessage = 'This session has no extra time to remove.';

                return;
            }

            // Update the session to remove extra time
            $updated = ExamSession::where('id', $sessionId)->update([
                'extra_time_minutes' => 0,
                'extra_time_added_by' => Auth::id(),
                'extra_time_added_at' => $now,
            ]);

            if ($updated) {
                // Log the action
                Log::info('Extra time removed', [
                    'user_id' => Auth::id(),
                    'session_id' => $sessionId,
                    'removed_minutes' => $currentExtraTime,
                    'student_id' => $this->viewingSession->student_id ?? null,
                    'exam_id' => $this->viewingSession->exam_id ?? null,
                ]);

                // Refresh the session data
                $this->viewingSession = ExamSession::with([
                    'student',
                    'exam.course',
                    'extraTimeAddedBy',
                    'responses.question.options',
                ])->find($sessionId);

                $this->successMessage = "Successfully removed {$currentExtraTime} minutes of extra time.";
            } else {
                $this->errorMessage = 'Failed to remove extra time.';
            }
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred: '.$e->getMessage();
            Log::error('Error removing extra time', [
                'error' => $e->getMessage(),
                'session_id' => $this->viewingSession->id ?? null,
                'user_id' => Auth::id(),
            ]);
        }
    }

    /**
     * Get session status (active, completed, expired)
     */
    public function getSessionStatus($session)
    {
        $now = now();
        
        // Check if session is completed (student has submitted)
        // A session is completed when completed_at is set and is in the past
        // Score may not be available yet if grading is pending
        if ($session->completed_at && $session->completed_at->isPast()) {
            return 'completed';
        }
        
        // Get the adjusted completion time (includes extra time)
        $adjustedTime = $session->adjustedCompletionTime;
        
        // If no adjusted time, session might be corrupted, treat as active
        if (!$adjustedTime) {
            return 'active';
        }
        
        // Check if time has expired (but not yet submitted)
        if ($now->gt($adjustedTime)) {
            return 'expired';
        }
        
        // Session is still within time limit
        return 'active';
    }
    
    /**
     * Show individual resume modal
     */
    public function showIndividualResumeModal($sessionId)
    {
        $session = ExamSession::find($sessionId);
        
        if (!$session) {
            $this->errorMessage = 'Session not found.';
            return;
        }
        
        $status = $this->getSessionStatus($session);
        if ($status === 'active') {
            $this->errorMessage = 'Session is already active and does not need to be resumed.';
            return;
        }
        
        $this->resumingSessionId = $sessionId;
        $this->individualResumeMinutes = 30;
        $this->individualResumeReason = '';
        $this->showIndividualResumeModal = true;
    }
    
    /**
     * Restore individual session with validation
     */
    public function confirmIndividualRestore()
    {
        $this->validate([
            'individualResumeMinutes' => 'required|integer|min:5|max:120',
            'individualResumeReason' => 'required|string|min:5',
        ]);
        
        try {
            app(\App\Services\Exams\DeferredExamSessionRestoration::class)
                ->schedule((int) $this->resumingSessionId, (int) $this->individualResumeMinutes, $this->individualResumeReason);

            $this->successMessage = 'Restoration queued. The student receives the approved time when they open their examination paper. The examination closing time remains in force.';
            $this->showIndividualResumeModal = false;
            $this->resumingSessionId = null;
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred while resuming the session: ' . $e->getMessage();
            Log::error('Error resuming individual session', [
                'error' => $e->getMessage(),
                'session_id' => $this->resumingSessionId,
                'user_id' => Auth::id(),
            ]);
        }
    }
    
    /**
     * Cancel individual resume modal
     */
    public function cancelIndividualResume()
    {
        $this->showIndividualResumeModal = false;
        $this->resumingSessionId = null;
        $this->individualResumeMinutes = 30;
        $this->individualResumeReason = '';
    }
    
    /**
     * Show bulk restore modal
     */
    public function showBulkRestoreModal()
    {
        if (empty($this->selectedSessions)) {
            $this->errorMessage = 'Please select at least one session to restore.';
            return;
        }
        
        $this->showBulkResumeModal = true;
        $this->bulkResumeMinutes = 30;
        $this->bulkResumeReason = '';
    }
    
    /**
     * Restore multiple selected sessions
     */
    public function bulkRestoreSelected()
    {
        $this->validate([
            'bulkResumeMinutes' => 'required|integer|min:5|max:120',
            'bulkResumeReason' => 'required|string|min:5',
        ]);
        
        if (empty($this->selectedSessions)) {
            $this->errorMessage = 'Please select at least one session to resume.';
            return;
        }
        
        try {
            $queued = 0;
            $skipped = 0;
            $failed = 0;
            foreach (array_unique($this->selectedSessions) as $sessionId) {
                try {
                    app(\App\Services\Exams\DeferredExamSessionRestoration::class)
                        ->schedule((int) $sessionId, (int) $this->bulkResumeMinutes, $this->bulkResumeReason);
                    $queued++;
                } catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                    $skipped++;
                    Log::warning('Exam restoration request skipped', [
                        'session_id' => $sessionId,
                        'reason' => $e->getMessage(),
                        'requested_by' => Auth::id(),
                    ]);
                } catch (\Throwable $e) {
                    $failed++;
                    Log::error('Unable to queue exam restoration', [
                        'session_id' => $sessionId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            $this->successMessage = "Restoration queued for {$queued} student(s); {$skipped} skipped; {$failed} failed. Timers begin on student entry, subject to exam closing time.";
            $this->selectedSessions = [];
            $this->showBulkResumeModal = false;
        } catch (\Exception $e) {
            $this->errorMessage = 'An error occurred during bulk resume: ' . $e->getMessage();
            Log::error('Error in bulk resume', [
                'error' => $e->getMessage(),
                'selected_sessions' => $this->selectedSessions,
                'user_id' => Auth::id(),
            ]);
        }
    }
    
    /**
     * Cancel bulk resume modal
     */
    public function cancelBulkResume()
    {
        $this->showBulkResumeModal = false;
        $this->bulkResumeMinutes = 30;
        $this->bulkResumeReason = '';
    }

    /**
     * Wrapper method to avoid Alpine.js conflicts
     */
    public function openResumeModal($sessionId)
    {
        return $this->showIndividualResumeModal($sessionId);
    }

    public function render()
    {
        $exams = Exam::where('status', 'active')
            ->orWhere('status', 'upcoming')
            ->with('course')
            ->orderBy('created_at', 'desc')
            ->get();

        $pendingRestoration = $this->viewingSession
            ? DB::table('exam_session_resume_requests')->where('exam_session_id', $this->viewingSession->id)
                ->whereNull('activated_at')->first()
            : null;

        return view('livewire.admin.exam-extra-time', [
            'pendingRestoration' => $pendingRestoration,
            'exams' => $exams,
            'examSessions' => $this->examSessions,
            'foundStudentsCount' => count($this->foundStudents),
        ]);
    }
}
