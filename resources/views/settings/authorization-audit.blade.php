<x-dashboard.default title="Authorization Audit">
    <div class="card">
        <div class="card-header"><div class="card-title"><h3 class="fw-bold">Authorization Audit</h3></div></div>
        <div class="card-body">
            <p class="text-muted">Read-only history of recorded access changes. Names reflect current records; IDs identify historical targets. Events before audit logging was enabled are not included.</p>
            <form method="GET" class="row g-3 align-items-end mb-6" action="{{ route('settings.authorization-audit') }}">
                <div class="col-md-3"><label for="type" class="form-label">Change type</label><select id="type" name="type" class="form-select"><option value="">All changes</option><option value="user" @selected(($filters['type'] ?? '') === 'user')>User access</option><option value="role" @selected(($filters['type'] ?? '') === 'role')>Role permissions</option><option value="permission" @selected(($filters['type'] ?? '') === 'permission')>Permission definitions</option></select></div>
                <div class="col-md-3"><label for="actor" class="form-label">Actor user ID</label><input id="actor" name="actor" type="number" min="1" class="form-control" value="{{ $filters['actor'] ?? '' }}"></div>
                <div class="col-md-3"><label for="target" class="form-label">Target ID</label><input id="target" name="target" type="number" min="1" class="form-control" value="{{ $filters['target'] ?? '' }}"></div>
                <div class="col-md-3"><button class="btn btn-primary">Filter</button> <a class="btn btn-light" href="{{ route('settings.authorization-audit') }}">Reset</a></div>
            </form>
            <p class="text-muted">{{ $events->total() }} recorded changes</p>
            <div class="table-responsive"><table class="table table-row-bordered align-middle">
                <thead><tr class="fw-bold"><th>Recorded at</th><th>Actor</th><th>Target</th><th>Previous access</th><th>New access</th></tr></thead>
                <tbody>@forelse($events as $event)
                    <tr><td>{{ $event->created_at }} @if($event->reason)<div class="text-muted">{{ $event->reason }}</div>@endif</td><td>{{ $event->actor_name ?? ($event->actor_id ? 'Unavailable user' : 'No actor recorded') }} @if($event->actor_id)<div class="text-muted">#{{ $event->actor_id }}</div>@endif</td><td><span class="badge badge-light">{{ ucfirst($event->type) }}</span><div>{{ $event->target_name ?? 'Unavailable target' }} #{{ $event->target_id }}</div></td>
                    @foreach(['before','after'] as $side)
                        <td>@forelse(json_decode($event->$side, true) ?? [] as $key => $value)<div class="fw-semibold">{{ ucfirst($key) }}</div><div class="text-break mb-2">{{ is_array($value) ? (implode(', ', $value) ?: 'None') : $value }}</div>@empty<span class="text-muted">No recorded values</span>@endforelse</td>
                    @endforeach
                    </tr>
                @empty<tr><td colspan="5" class="text-center text-muted py-8">No recorded changes match these filters.</td></tr>@endforelse</tbody>
            </table></div>
            {{ $events->links('pagination::bootstrap-5') }}
        </div>
    </div>
</x-dashboard.default>
