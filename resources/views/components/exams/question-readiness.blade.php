@props(['report'])
<div class="card border mb-5">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h4 class="mb-0">Examination readiness</h4>
            <span class="badge bg-{{ $report['ready'] ? 'success' : 'danger' }}">
                {{ $report['ready'] ? 'Ready for assignment' : 'Insufficient unique questions' }}
            </span>
        </div>
        <div class="row g-3 mb-3">
            @foreach (['records' => 'Question records', 'unique' => 'Unique content', 'selectable' => 'Selectable for paper', 'target' => 'Required per student'] as $key => $label)
                <div class="col-6 col-lg-3">
                    <div class="border rounded p-3 h-100">
                        <div class="text-muted">{{ $label }}</div>
                        <div class="fs-3 fw-bold">{{ $report[$key] ?: ($key === 'target' ? 'All available' : '0') }}</div>
                    </div>
                </div>
            @endforeach
        </div>
        @if (!$report['ready'])
            <div class="alert alert-warning">Activation requires sufficient unique questions. {{ $report['deficit'] }} additional selectable questions needed for the configured paper size.</div>
        @endif
        <details>
            <summary class="fw-semibold">{{ $report['duplicates']->count() }} duplicate content groups</summary>
            <p class="text-muted mt-2">Matching text ignores case, HTML formatting and whitespace. Review the question IDs in the question bank. Similar wording is not automatically detected.</p>
            @forelse ($report['duplicates'] as $group)
                <div class="border rounded p-3 mb-2">
                    <div>{{ \Illuminate\Support\Str::limit(strip_tags($group->first()->question_text), 250) }}</div>
                    <small class="text-muted">Question IDs: {{ $group->pluck('id')->implode(', ') }}</small>
                </div>
            @empty
                <p>No matching question content found.</p>
            @endforelse
        </details>
    </div>
</div>
