<x-dashboard.default>
    <div class="container-fluid py-4">
        @php
            $counts = $report['counts'];
            $labels = \App\Services\Exams\ExamCohortIntegrityReport::FILTERS;
            $states = ['active'=>'primary','submitted'=>'success','expired_open'=>'warning','restoration_waiting'=>'info','not_started'=>'secondary'];
        @endphp
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-5">
            <div>
                <a href="{{ route('exams.show', $exam->id) }}" class="text-muted small mb-2 d-inline-block">← Examination details</a>
                <h1 class="mb-2">Cohort integrity audit</h1>
                <p class="text-muted mb-0">{{ $exam->display_title }} · Exam #{{ $exam->id }} · Scanned {{ $report['as_of']->format('d M Y, H:i:s') }}</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a class="btn btn-light-primary" href="{{ route('exams.monitor', $exam->id) }}">Live monitoring</a>
                <a class="btn btn-light-primary" href="{{ route('exams.integrity.show', ['examId'=>$exam->id,'filter'=>$filter,'search'=>$search]) }}">Refresh scan</a>
                <a class="btn btn-primary" href="{{ route('exams.integrity.export', ['examId'=>$exam->id,'filter'=>$filter,'search'=>$search]) }}">Export filtered CSV</a>
            </div>
        </div>

        <div class="row g-3 mb-5">
            @foreach(['all'=>'Recorded sessions','submitted'=>'Submitted','active'=>'In progress','expired_open'=>'Expired, not submitted','restoration_waiting'=>'Restoration waiting','attention'=>'Needs investigation'] as $key=>$label)
                <div class="col-6 col-md-4 col-xl-2">
                    <a class="card h-100 text-decoration-none {{ $filter === $key ? 'border border-primary' : '' }}" href="{{ route('exams.integrity.show',['examId'=>$exam->id,'filter'=>$key]) }}">
                        <div class="card-body p-4"><div class="text-muted fw-semibold">{{ $label }}</div><div class="fs-2x fw-bold {{ $key === 'attention' && $counts[$key] ? 'text-danger' : ($key === 'expired_open' && $counts[$key] ? 'text-warning' : 'text-gray-900') }}">{{ number_format($counts[$key]) }}</div></div>
                    </a>
                </div>
            @endforeach
        </div>

        <div class="card mb-5">
            <div class="card-body p-4 p-lg-6">
                <h4 class="mb-3">Investigation signals</h4>
                <div class="row g-2 mb-3">
                    @foreach(['discrepancy'=>'Browser discrepancies','pending_recovery'=>'Recovery pending','invalid'=>'Invalid records','drift'=>'Changed since receipt','low_completion'=>'Below 50% answered','unconfirmed'=>'No browser confirmation','unverified'=>'No current receipt','not_started'=>'Not started'] as $key=>$label)
                        <div class="col-6 col-lg-3"><a class="d-flex align-items-center justify-content-between border rounded p-3 gap-2 text-decoration-none {{ $filter===$key ? 'border-primary' : '' }}" href="{{ route('exams.integrity.show',['examId'=>$exam->id,'filter'=>$key]) }}"><span class="text-gray-800">{{ $label }}</span><span class="fw-bold text-gray-900">{{ $counts[$key] }}</span></a></div>
                    @endforeach
                </div>
                <p class="text-muted mb-0 small">{{ $counts['overdue'] }} expired for at least two minutes without a submission · {{ $counts['unscored'] }} submitted without a score · {{ $counts['approved_recovery'] }} sessions have approved recovery decisions. Signals may overlap. A low answered count, missing historical receipt or absent browser confirmation does not prove answer loss. This scan measures recorded sessions, not enrolled students who never started. Records can change during a scan; refresh before acting on newly flagged cases.</p>
            </div>
        </div>

        <div class="card">
            <div class="card-body p-4 p-lg-6">
                <form method="GET" class="row g-3 align-items-end mb-4" action="{{ route('exams.integrity.show',$exam->id) }}">
                    <div class="col-md-5"><label for="audit-search" class="form-label">Find candidate or session</label><input id="audit-search" name="search" type="search" class="form-control" value="{{ $search }}" maxlength="80" placeholder="Name, student number, user ID or session ID"></div>
                    <div class="col-md-4"><label for="audit-filter" class="form-label">Filter</label><select id="audit-filter" name="filter" class="form-select">@foreach($labels as $value=>$label)<option value="{{ $value }}" @selected($value===$filter)>{{ $label }}</option>@endforeach</select></div>
                    <div class="col-md-3 d-flex gap-2"><button class="btn btn-primary flex-grow-1">Apply</button><a href="{{ route('exams.integrity.show',$exam->id) }}" class="btn btn-light">Clear</a></div>
                </form>
                <div class="d-flex align-items-center justify-content-between mb-3"><h4 class="mb-0">Session evidence</h4><span class="text-muted">{{ number_format($report['sessions']->total()) }} matching sessions</span></div>
                <div class="table-responsive">
                    <table class="table align-middle table-row-dashed table-row-gray-300 gy-4">
                        <thead class="text-gray-600 fw-semibold"><tr><th style="min-width:155px">Candidate</th><th style="min-width:140px">Session status</th><th style="min-width:130px">Server now</th><th style="min-width:180px">Submission receipt</th><th style="min-width:130px">Browser report</th><th style="min-width:155px">Recovery evidence</th><th style="min-width:195px">Review signals</th></tr></thead>
                        <tbody>
                        @forelse($report['sessions'] as $row)
                            <tr>
                                <td><div class="fw-semibold">{{ $row['student_name'] }}</div><div class="small text-muted">{{ $row['student_number'] ?: 'User #'.$row['user_id'] }}</div><div class="small text-muted">Session #{{ $row['session_id'] }}</div></td>
                                <td><span class="badge badge-light-{{ $states[$row['state']] }}">{{ $labels[$row['state']] }}</span>
                                    @if($row['completed_at'])<div class="small text-muted mt-1">{{ $row['automatic'] ? 'Automatic' : 'Manual' }} · {{ $row['completed_at']->format('d M, H:i:s') }}</div>
                                    @elseif($row['deadline'])<div class="small text-muted mt-1">Due {{ $row['deadline']->format('d M, H:i:s') }}</div>@endif
                                    @if($row['last_activity'])<div class="small text-muted">Last recorded activity {{ $row['last_activity']->format('H:i:s') }}</div>@endif
                                </td>
                                <td><div class="fw-bold">{{ $row['saved'] }} / {{ $row['assigned'] ?: '—' }}</div><div class="small text-muted">Valid saved / assigned</div><div class="small">Score: {{ $row['score'] ?? '—' }}</div></td>
                                <td>@if($row['receipt'])<div class="fw-semibold">{{ $row['receipt_saved'] }} / {{ $row['receipt_assigned'] }}</div><div class="small text-muted">Score: {{ $row['receipt_score'] }}</div><div class="small text-break" style="max-width:180px">{{ $row['receipt'] }}</div>@elseif($row['unverified'])<span class="badge badge-light-secondary">No current receipt</span>@else<span class="text-muted">—</span>@endif</td>
                                <td>@if($row['discrepancy'])<div class="fw-semibold text-warning">{{ $row['browser_count'] }} reported</div><div>{{ $row['different_count'] }} differing answers</div><small class="text-muted">Latest discrepancy</small>@endif
                                    @if($row['receipt'])<div class="small {{ $row['unconfirmed'] ? 'text-muted' : 'text-success' }}">{{ $row['unconfirmed'] ? 'Not confirmed' : 'Matching snapshot received' }}</div>@elseif(!$row['discrepancy'])<span class="text-muted">—</span>@endif</td>
                                <td><div>{{ $row['pending_count'] }} pending · {{ $row['approved_count'] }} approved</div><small class="text-muted">{{ $row['rejected_count'] }} rejected (all attempts)</small>@if($row['explained_additions'])<div class="small text-success">{{ $row['explained_additions'] }} additions explained by decisions</div>@endif
                                    @if($row['pending_count'] + $row['approved_count'] + $row['rejected_count'] > 0 && auth()->user()->hasAnyRole(['System','Super Admin']))<a href="{{ route('exams.answer-recovery',['session'=>$row['session_id']]) }}" class="small">Review evidence</a>@endif</td>
                                <td><div class="d-flex flex-wrap gap-1">
                                        @if($row['overdue'])<span class="badge badge-light-danger">Overdue submission</span>@endif
                                        @if($row['unscored'])<span class="badge badge-light-danger">Missing score</span>@endif
                                        @if($row['invalid_rows'])<span class="badge badge-light-danger">{{ $row['invalid_rows'] }} invalid rows now</span>@endif
                                        @if($row['receipt_invalid_rows'])<span class="badge badge-light-warning">{{ $row['receipt_invalid_rows'] }} invalid at submission</span>@endif
                                        @if($row['bad_receipt'])<span class="badge badge-light-danger">Receipt anomaly</span>@endif
                                        @if($row['missing_paper'])<span class="badge badge-light-warning">No assigned paper</span>@endif
                                        @if($row['discrepancy'])<span class="badge badge-light-warning">Reported difference</span>@endif
                                        @if($row['answer_differences'])<span class="badge badge-light-danger">{{ $row['answer_differences'] }} unexplained changes</span>@endif
                                        @if($row['score_changed'])<span class="badge badge-light-danger">Unexplained score change</span>@endif
                                        @if($row['pending_recovery'])<span class="badge badge-light-warning">Review pending</span>@endif
                                        @if($row['low_completion'])<span class="badge badge-light-secondary">Below 50%</span>@endif
                                        @if(!$row['attention'] && !$row['low_completion'])<span class="text-muted small">No investigation signal</span>@endif
                                    </div>
                                    @if($row['student_number'] && auth()->user()->hasAnyRole(['System','Super Admin']))
                                        <a class="small mt-2 d-inline-block" href="{{ route('exam.response.tracker', ['student_id'=>$row['student_number'],'exam_id'=>$exam->id,'session_id'=>$row['session_id']]) }}">Inspect student session</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center py-6 text-muted">No sessions match this filter.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $report['sessions']->links('pagination::bootstrap-5') }}</div>
                <p class="small text-muted mb-0">Audit is read-only and runs only on request. Active sessions may change while it is being scanned. No answer text, device data or access tokens are included in the CSV.</p>
            </div>
        </div>
    </div>
</x-dashboard.default>
