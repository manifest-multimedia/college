<x-dashboard.default>
    <div class="container-fluid py-4">
        @livewire('exam-live-monitoring', ['examId' => $exam->id], key('live-monitor-'.$exam->id))
    </div>
</x-dashboard.default>
