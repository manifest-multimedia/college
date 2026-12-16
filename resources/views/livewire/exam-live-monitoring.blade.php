<div>
    @php($counts = $report['counts'])
    @php($labels = \App\Services\Exams\ExamLiveMonitor::FILTERS)
    <div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
        <div>
            <a href="{{ route('exams.show',$exam->id) }}" class="small text-muted">← Examination details</a>
            <h1 class="mt-2 mb-1">Live examination monitoring</h1>
            <div class="text-muted">{{ $exam->display_title }} · Exam #{{ $exam->id }}</div>
        </div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            @if($autoRefresh)
                <span wire:key="monitor-running" wire:poll.30s.visible class="small text-muted">Last refreshed {{ $report['as_of']->format('H:i:s') }}</span>
            @else
                <span wire:key="monitor-paused" class="small text-muted">Paused · {{ $report['as_of']->format('H:i:s') }}</span>
            @endif
            <button type="button" class="btn btn-light-primary btn-sm" wire:click="$refresh" wire:loading.attr="disabled">Refresh now</button>
            <button type="button" class="btn btn-light btn-sm" wire:click="$toggle('autoRefresh')">{{ $autoRefresh ? 'Pause refresh' : 'Resume refresh' }}</button>
            @if(\Illuminate\Support\Facades\Route::has('exams.integrity.show'))
                <a href="{{ route('exams.integrity.show',$exam->id) }}" class="btn btn-primary btn-sm">Integrity audit</a>
            @endif
        </div>
    </div>
    <div class="row g-3 mb-4">
        @foreach(['all'=>'Recorded sessions','active'=>'In progress','attention'=>'Needs attention','stale'=>'Stale heartbeat','pending'=>'Pending changes','submitted'=>'Submitted'] as $key=>$label)
            <div class="col-6 col-lg-2">
                <button type="button" wire:click="$set('filter','{{ $key }}')" class="card text-start w-100 {{ $filter === $key ? 'border border-primary' : 'border-0' }}">
                    <span class="card-body p-4"><span class="d-block text-muted fw-semibold">{{ $label }}</span><span class="fs-2x fw-bold {{ in_array($key,['attention','stale','pending']) && $counts[$key] ? 'text-warning' : 'text-body' }}">{{ number_format($counts[$key]) }}</span></span>
                </button>
            </div>
        @endforeach
    </div>
    <div class="card mb-4">
        <div class="card-body p-4">
            <div class="fw-semibold mb-2">Submission status</div>
            <div class="d-flex flex-wrap gap-3 small">
                <span class="text-success">{{ $counts['verified'] }} receipt confirmed by browser</span>
                <span>{{ $counts['unconfirmed'] }} submitted without matching browser confirmation</span>
                <span class="text-warning">{{ $counts['discrepancy'] }} reported discrepancies</span>
                <span class="text-danger">{{ $counts['overdue'] }} overdue submissions</span>
                <span class="text-muted">{{ $counts['unknown'] }} open sessions without progress telemetry</span>
            </div>
            <p class="text-muted small mb-0 mt-2">Browser reports are advisory, not proof of lost answers or misconduct. Pending changes may be normal while saving. A heartbeat becomes stale after 3 minutes; missing telemetry may indicate an older client. Expired sessions become overdue after 2 minutes. Refresh before intervening.</p>
        </div>
    </div>
    <div class="card">
        <div class="card-body p-4">
            <div class="row g-3 align-items-end mb-4">
                <div class="col-md-5"><label for="monitor-search" class="form-label">Find candidate or session</label><input id="monitor-search" maxlength="80" class="form-control" wire:model.live.debounce.500ms="search" placeholder="Name, student number, user or session ID"></div>
                <div class="col-md-4"><label for="monitor-filter" class="form-label">Filter</label><select id="monitor-filter" class="form-select" wire:model.live="filter">@foreach($labels as $value=>$label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                <div class="col-md-3 text-md-end text-muted">{{ $report['sessions']->total() }} matching sessions</div>
            </div>
            <div class="table-responsive">
                <table class="table align-middle table-row-dashed gy-4">
                    <thead class="text-muted fw-semibold"><tr><th>Candidate</th><th>Session</th><th>Server saved</th><th>Browser report</th><th>Last successful sync</th><th>Review signals</th></tr></thead>
                    <tbody>
                        @forelse($report['sessions'] as $row)
                            <tr wire:key="monitor-row-{{ $row['session_id'] }}">
                                <td><div class="fw-semibold">{{ $row['name'] }}</div><div class="small text-muted">{{ $row['number'] ?: 'User #'.$row['user_id'] }} · Session #{{ $row['session_id'] }}</div></td>
                                <td><span class="badge badge-light-{{ match($row['state']) {'submitted'=>'success','expired'=>'warning','active'=>'primary',default=>'secondary'} }}">{{ $labels[$row['state']] }}</span>
                                    @if($row['deadline'])<div class="small text-muted">Due {{ $row['deadline']->format('H:i:s') }}</div>@endif
                                    @if($row['completed_at'])<div class="small text-muted">{{ $row['automatic'] ? 'Auto' : 'Manual' }} · {{ $row['completed_at']->format('H:i:s') }}</div>@endif
                                </td>
                                <td><div class="fw-bold">{{ $row['saved'] }} / {{ $row['assigned'] ?: '—' }}</div><div class="small text-muted">Revision {{ $row['server_revision'] }}</div>
                                    @if($row['assigned'])<div class="progress h-5px mt-1" style="min-width:90px" role="progressbar" aria-label="Server saved responses" aria-valuenow="{{ $row['saved'] }}" aria-valuemax="{{ $row['assigned'] }}"><div class="progress-bar bg-success" style="width:{{ min(100,100*$row['saved']/$row['assigned']) }}%"></div></div>@endif
                                </td>
                                <td>@if($row['seen'])<div class="fw-semibold">{{ $row['browser_answered'] }} answered · {{ $row['browser_pending'] }} pending</div><div class="small {{ $row['stale'] ? 'text-warning' : 'text-muted' }}">{{ ucfirst($row['sync_status']) }} · {{ $row['seen']->format('H:i:s') }}{{ $row['stale'] ? ' (stale)' : '' }}</div>
                                    @elseif($row['unknown'])<span class="text-muted small">No telemetry received</span>
                                    @elseif($row['receipt'])<div class="small text-break">{{ $row['receipt_saved'] }} / {{ $row['receipt_assigned'] }} at submission</div><span class="badge badge-light-{{ $row['verified'] ? 'success' : 'warning' }}">{{ $row['verified'] ? 'Receipt confirmed' : 'Not confirmed' }}</span>
                                    @elseif($row['state'] === 'submitted')<span class="text-muted small">No current receipt</span>
                                    @else<span class="text-muted">—</span>@endif</td>
                                <td><div>{{ $row['last_sync']?->format('H:i:s') ?? 'Not recorded' }}</div>@if($row['last_activity'])<small class="text-muted">Activity {{ $row['last_activity']->format('H:i:s') }}</small>@endif</td>
                                <td><div class="d-flex flex-wrap gap-1">
                                    @if($row['overdue'])<span class="badge badge-light-danger">Overdue submission</span>@endif
                                    @if($row['stale'])<span class="badge badge-light-warning">Heartbeat stale</span>@endif
                                    @if($row['pending'])<span class="badge badge-light-warning">Check unsaved changes</span>@endif
                                    @if($row['storage_warning'])<span class="badge badge-light-danger">Local recovery unavailable</span>@endif
                                    @if($row['revision_mismatch'])<span class="badge badge-light-info">Revision differs</span>@endif
                                    @if($row['discrepancy'])<span class="badge badge-light-danger">Receipt discrepancy</span>@endif
                                    @if($row['receipt_anomaly'])<span class="badge badge-light-danger">Receipt anomaly</span>@endif
                                    @if($row['unscored'])<span class="badge badge-light-danger">Missing score</span>@endif
                                    @if(!$row['assigned'] && in_array($row['state'],['active','expired']))<span class="badge badge-light-danger">Missing assigned paper</span>@endif
                                    @if(!$row['attention'])<span class="text-muted small">—</span>@endif
                                </div></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-6">No matching examination sessions.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $report['sessions']->links() }}
        </div>
    </div>
</div>
