<?php

namespace App\Livewire;

use App\Services\Exams\AnswerRecoveryDecision;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class ExamAnswerRecovery extends Component
{
    use WithPagination;

    public array $selected = [];
    public string $reason = '';
    public ?int $requestId = null;

    #[Url(as: 'session')]
    public string $sessionFilter = '';

    private function authorizeReview(): void
    {
        abort_unless(Auth::user()?->hasAnyRole(['System', 'Super Admin']), 403);
    }

    public function mount(): void
    {
        $this->authorizeReview();
    }

    public function review(int $id): void
    {
        $this->authorizeReview();
        $this->requestId = $id;
        $this->selected = [];
        $this->reason = '';
    }

    public function decide(bool $approve): void
    {
        $this->authorizeReview();
        $this->validate(['requestId'=>'required|integer', 'reason'=>'required|string|max:4000', 'selected'=>'array']);
        try {
            app(AnswerRecoveryDecision::class)->decide($this->requestId, $this->selected, $this->reason, $approve);
            $this->reset('requestId', 'selected', 'reason');
            session()->flash('message', 'Recovery decision recorded.');
        } catch (\DomainException $e) {
            $this->addError('reason', $e->getMessage());
        }
    }

    public function render()
    {
        $this->authorizeReview();
        $requests = DB::table('exam_answer_recovery_requests as r')
            ->join('exam_sessions as s', 's.id', '=', 'r.exam_session_id')
            ->join('exams as e', 'e.id', '=', 's.exam_id')
            ->leftJoin('exam_answer_recovery_decisions as d', 'd.request_id', '=', 'r.id')
            ->when($this->sessionFilter !== '', fn ($query) => $query->where('r.exam_session_id', ctype_digit($this->sessionFilter) ? (int) $this->sessionFilter : 0))
            ->select('r.*', 'e.title as exam_title', 'd.decision')
            ->orderByDesc('r.id')->paginate(20);
        $students = \App\Models\Student::whereIn('user_id', $requests->pluck('student_id')->unique())->get()->keyBy('user_id');
        $evidence = $this->requestId ? DB::table('exam_answer_recovery_requests')->find($this->requestId) : null;
        $answers = $evidence ? json_decode($evidence->answers, true, 512, JSON_THROW_ON_ERROR) : [];
        $questions = DB::table('questions')->whereIn('id', array_keys($answers))->get()->keyBy('id');
        $saved = $evidence ? DB::table('responses')->where('exam_session_id', $evidence->exam_session_id)
            ->whereIn('question_id', array_keys($answers))->get()->groupBy('question_id') : collect();
        $options = DB::table('options')->whereIn('question_id', array_keys($answers))->get()->keyBy('id');
        $decision = $evidence ? DB::table('exam_answer_recovery_decisions')->where('request_id', $evidence->id)->first() : null;
        return view('livewire.exam-answer-recovery', compact('requests', 'evidence', 'answers', 'questions', 'saved', 'decision', 'students', 'options'));
    }
}
