<?php

namespace App\Livewire;

use App\Services\Exams\ExamLiveMonitor;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class ExamLiveMonitoring extends Component
{
    use WithPagination;

    #[Locked]
    public int $examId;
    public string $search = '';
    public string $filter = 'all';
    public bool $autoRefresh = true;

    public function mount(int $examId): void
    {
        $this->examId = $examId;
    }

    public function updatedSearch(): void { $this->resetPage(); }
    public function updatedFilter(): void { $this->resetPage(); }

    public function render()
    {
        $monitor = app(ExamLiveMonitor::class);
        // Permissions must be enforced on every refreshed Livewire request.
        $exam = $monitor->authorizedExam($this->examId, auth()->user());
        $filter = array_key_exists($this->filter, ExamLiveMonitor::FILTERS) ? $this->filter : 'all';
        $report = $monitor->inspect($exam, $filter, mb_substr(trim($this->search),0,80), max(1,(int) $this->getPage()));
        return view('livewire.exam-live-monitoring', compact('exam','report'));
    }
}
