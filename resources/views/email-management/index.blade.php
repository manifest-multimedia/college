<x-dashboard.default>
    <x-slot name="title">Email Management</x-slot>
    <div class="container-fluid email-management">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-4 mb-7">
            <div><div class="text-muted fs-7 mb-2">INSTITUTION EMAIL</div><h1 class="fw-bold mb-2">Mailboxes</h1><p class="text-muted mb-0">Manage your team's email accounts in one place.</p></div>
            <a href="{{ route('email-management.create') }}" class="btn btn-primary"><i class="fas fa-plus me-2" aria-hidden="true"></i>Create Mailbox</a>
        </div>
        @include('email-management.alerts')
        @if($error)<div class="alert alert-warning mb-6" role="alert"><strong>Mailboxes could not be loaded.</strong> {{ $error }} <a class="fw-bold ms-2" href="{{ route('email-management.index', request()->query()) }}">Try again</a></div>@endif
        <div class="row g-5 mb-7">
            @foreach([['Mailboxes', $total, 'fa-envelope'], ['Active accounts', $active, 'fa-user-check'], ['Storage used', number_format($usedMb / 1024, 2).' GB', 'fa-database']] as [$label, $value, $icon])
                <div class="col-md-4"><div class="card h-100 border-0 shadow-sm"><div class="card-body d-flex align-items-center gap-4 py-6"><span class="symbol symbol-50px"><span class="symbol-label bg-light-primary"><i class="fas {{ $icon }} text-primary fs-3" aria-hidden="true"></i></span></span><div><div class="text-muted mb-1">{{ $label }}</div><div class="fs-2 fw-bold">{{ $error ? '—' : $value }}</div></div></div></div></div>
            @endforeach
        </div>
        <div class="card shadow-sm mb-7">
            <div class="card-header align-items-center py-4 gap-3"><h2 class="card-title fw-bold mb-0">Your mailboxes</h2><span class="text-muted fs-7">{{ $error ? 'Unavailable' : $mailboxes->total().' results' }}</span></div>
            <div class="card-body">
                <form method="GET" action="{{ route('email-management.index') }}" class="row g-3 align-items-end mb-6" role="search">
                    <div class="col-lg-5"><label for="mailbox-search" class="form-label">Search mailboxes</label><input type="search" id="mailbox-search" name="search" class="form-control" value="{{ $filters['search'] ?? '' }}" placeholder="Search a name or email address" maxlength="100"></div>
                    <div class="col-lg-3"><label for="mailbox-domain" class="form-label">Domain</label><select id="mailbox-domain" name="domain" class="form-select"><option value="">All managed domains</option>@foreach($domains as $domain)<option value="{{ $domain }}" @selected(($filters['domain'] ?? '') === $domain)>{{ $domain }}</option>@endforeach</select></div>
                    <div class="col-lg-2"><label for="mailbox-status" class="form-label">Status</label><select id="mailbox-status" name="status" class="form-select"><option value="">All statuses</option>@foreach([1 => 'Active', 2 => 'Login disabled', 0 => 'Inactive'] as $state => $label)<option value="{{ $state }}" @selected((string) ($filters['status'] ?? '') === (string) $state)>{{ $label }}</option>@endforeach</select></div>
                    <div class="col-lg-2 d-flex gap-2"><button class="btn btn-primary" type="submit">Filter</button><a class="btn btn-light" href="{{ route('email-management.index') }}">Clear</a></div>
                </form>
                @if(!$error)
                <div class="table-responsive">
                    <table class="table align-middle table-row-dashed gy-5"><thead><tr class="text-muted fw-semibold"><th>Mailbox</th><th>Status</th><th style="min-width:180px">Storage</th><th class="text-end">Messages</th><th class="text-end">Manage</th></tr></thead><tbody>
                        @forelse($mailboxes as $mailbox)
                            @php($percent = $mailbox['quota_bytes'] > 0 ? min(100, $mailbox['used_bytes'] / $mailbox['quota_bytes'] * 100) : 0)
                            <tr>
                                <td><div class="d-flex align-items-center gap-3"><span class="symbol symbol-40px flex-shrink-0"><span class="symbol-label bg-light-primary text-primary fw-bold">{{ mb_strtoupper(mb_substr($mailbox['name'] ?: $mailbox['address'], 0, 1)) }}</span></span><div><div class="fw-bold text-gray-900 text-break">{{ $mailbox['name'] ?: 'Unnamed mailbox' }}</div><div class="text-muted text-break fs-7">{{ $mailbox['address'] }}</div></div></div></td>
                                <td><span class="badge {{ [1 => 'badge-light-success', 2 => 'badge-light-warning', 0 => 'badge-light-secondary'][$mailbox['active']] ?? 'badge-light-secondary' }}">{{ [1 => 'Active', 2 => 'Login disabled', 0 => 'Inactive'][$mailbox['active']] ?? 'Unknown' }}</span></td>
                                <td><div class="fs-7 mb-2">{{ number_format($mailbox['used_bytes'] / 1048576, 1) }} MB <span class="text-muted">of {{ $mailbox['quota_bytes'] > 0 ? number_format($mailbox['quota_bytes'] / 1048576).' MB' : 'unlimited' }}</span></div><div class="progress h-5px"><div class="progress-bar {{ $percent >= 90 ? 'bg-danger' : ($percent >= 75 ? 'bg-warning' : 'bg-primary') }}" role="progressbar" style="width:{{ $percent }}%" aria-label="Storage usage for {{ $mailbox['address'] }}" aria-valuenow="{{ round($percent) }}" aria-valuemin="0" aria-valuemax="100"></div></div></td>
                                <td class="text-end">{{ number_format($mailbox['messages']) }}</td>
                                <td class="text-end"><a class="btn btn-sm btn-light-primary" href="{{ route('email-management.edit', $mailbox['address']) }}" aria-label="Edit {{ $mailbox['address'] }}">Edit Profile</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center py-12"><i class="fas fa-inbox fs-2x text-muted mb-4" aria-hidden="true"></i><h3 class="fs-5">{{ !empty($filters['search']) || !empty($filters['domain']) || isset($filters['status']) && $filters['status'] !== '' ? 'No matching mailboxes' : 'No mailboxes yet' }}</h3><p class="text-muted">Change your filters or create your first mailbox.</p><a href="{{ route('email-management.create') }}" class="btn btn-sm btn-primary">Create Mailbox</a></td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                {{ $mailboxes->links() }}
                @endif
            </div>
        </div>
        @if($activity->isNotEmpty())
            <div class="card shadow-sm"><div class="card-header"><h2 class="card-title fw-bold">Recent changes</h2></div><div class="card-body"><div class="table-responsive"><table class="table table-row-dashed align-middle mb-0"><thead><tr class="text-muted"><th>Mailbox</th><th>Action</th><th>Outcome</th><th class="text-end">Time</th></tr></thead><tbody>@foreach($activity as $event)<tr><td class="text-break">{{ $event->mailbox }}</td><td>{{ ucfirst($event->action) }}</td><td>{{ ['pending' => 'Awaiting confirmation', 'succeeded' => 'Confirmed', 'failed' => 'Rejected', 'unknown' => 'Refresh to check result'][$event->outcome] ?? 'Review required' }}</td><td class="text-end text-muted">{{ \Illuminate\Support\Carbon::parse($event->created_at)->format('d M Y, H:i') }}</td></tr>@endforeach</tbody></table></div></div></div>
        @endif
    </div>
</x-dashboard.default>
