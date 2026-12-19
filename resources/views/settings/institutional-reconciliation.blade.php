<x-dashboard.default title="Institutional Reconciliation">
    <div class="card mb-5">
        <div class="card-header"><div class="card-title"><h3 class="fw-bold">Account inventory</h3></div></div>
        <div class="card-body">
            @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
            @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
            <p class="text-muted">Account inventory is read-only. A missing role, matching email or absent audit history is not proof of entitlement.</p>
            <form method="GET" action="{{ route('settings.institutional-reconciliation') }}" class="row g-3 align-items-end mb-5">
                <div class="col-md-3">
                    <label for="scope" class="form-label">Account scope</label>
                    <select id="scope" name="scope" class="form-select">
                        @foreach(['all'=>'All accounts','roleless'=>'Without roles','unbound'=>'Without AuthCentral binding'] as $value=>$label)
                            <option value="{{ $value }}" @selected(($filters['scope'] ?? 'all') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3"><label for="account" class="form-label">Account ID</label><input id="account" type="number" min="1" name="account" class="form-control" value="{{ $filters['account'] ?? '' }}"></div>
                <div class="col-md-4">
                    <label class="form-check"><input type="checkbox" name="provider" value="1" class="form-check-input" @checked($filters['provider'] ?? false)> Check this page against AuthCentral (read-only)</label>
                    <small class="text-muted">Regular authentication never contacts the provider.</small>
                </div>
                <div class="col-md-2"><button type="submit" class="btn btn-primary">Filter</button></div>
            </form>
            <div class="d-flex flex-wrap gap-3 mb-4 align-items-center">
                <span class="text-muted">{{ $users->total() }} matching local accounts · provider checks are page-scoped</span>
                <a href="{{ route('settings.role-reconciliation') }}" class="btn btn-sm btn-light-primary">Review missing roles</a>
                <a href="{{ route('settings.authorization-audit') }}" class="btn btn-sm btn-light">Authorization audit</a>
            </div>
            <div class="table-responsive"><table class="table table-row-bordered align-middle">
                <thead><tr><th>Account</th><th>Local access</th><th>Entitlement review</th><th>Provider identity</th></tr></thead>
                <tbody>@forelse($rows as $row)
                    <tr>
                        <td><strong>{{ $row['user']->name }}</strong><div class="text-muted">#{{ $row['user']->id }} · {{ $row['user']->email }}</div></td>
                        <td>{{ implode(', ', $row['roles']) ?: 'No roles' }}<div class="text-muted">{{ $row['direct_permissions'] }} direct permissions</div></td>
                        <td><span class="badge {{ $row['role_state'] === 'assigned' ? 'badge-light-success' : 'badge-light-warning' }}">{{ $roleLabels[$row['role_state']] }}</span></td>
                        <td><span class="badge {{ in_array($row['identity_state'],['verified','regular']) ? 'badge-light-success' : 'badge-light-warning' }}">{{ $identityLabels[$row['identity_state']] }}</span>@if($row['user']->authcentral_user_id)<div class="text-muted">External ID: {{ $row['user']->authcentral_user_id }}</div>@endif</td>
                    </tr>
                @empty<tr><td colspan="4" class="text-center text-muted">No matching accounts.</td></tr>@endforelse</tbody>
            </table></div>
            {{ $users->links('pagination::bootstrap-5') }}
        </div>
    </div>
    <div class="card">
        <div class="card-header"><div class="card-title"><h3 class="fw-bold">Verified identity requests</h3></div></div>
        <div class="card-body">
            @unless($reviewEnabled)<div class="alert alert-warning">Review decisions are disabled. Enable them only after the institution’s identity integration has been accepted.</div>@endunless
            <p class="text-muted">Requests originate from local password confirmation and provider authentication, not from email matching. A different System user must verify and approve a current request. Approval never grants a role.</p>
            <div class="table-responsive"><table class="table table-row-bordered align-middle"><thead><tr><th>Account</th><th>Provider proof</th><th>Review status</th><th>Decision</th></tr></thead><tbody>
            @forelse($requests as $review)
                @php($expired = now()->gte(\Illuminate\Support\Carbon::parse($review->expires_at)))
                <tr><td>{{ $review->name ?? 'Deleted account' }}<div class="text-muted">#{{ $review->user_id }} · {{ $review->email }}</div></td>
                    <td>{{ $review->issuer }} / #{{ $review->external_id }}<div class="text-muted">Expires {{ $review->expires_at }}</div></td>
                    <td><span class="badge badge-light-{{ $review->status === 'approved' ? 'success' : 'warning' }}">{{ $review->status === 'pending' && $expired ? 'Expired — fresh proof required' : ucfirst($review->status) }}</span>@if($review->reviewer_id)<div class="text-muted">Reviewed by #{{ $review->reviewer_id }}</div><div>{{ $review->reason }}</div>@endif</td>
                    <td>
                        @if($reviewEnabled && $review->status === 'pending' && (int)$review->user_id !== auth()->id())
                            <a href="{{ route('settings.institutional-reconciliation.preview',$review->id) }}" class="btn btn-sm btn-light-primary">Preview decision</a>
                        @elseif((int)$review->user_id === auth()->id() && $review->status === 'pending')<span class="text-muted">Independent reviewer required</span>@else — @endif
                    </td>
                </tr>
            @empty<tr><td colspan="4" class="text-center text-muted">No verified identity requests yet.</td></tr>@endforelse
            </tbody></table></div>{{ $requests->links('pagination::bootstrap-5') }}
        </div>
    </div>
</x-dashboard.default>
