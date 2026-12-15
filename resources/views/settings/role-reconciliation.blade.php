<x-dashboard.default title="Role Reconciliation">
    <div class="card">
        <div class="card-header"><div class="card-title"><h3 class="fw-bold">Role Reconciliation</h3></div></div>
        <div class="card-body">
            <div class="alert alert-warning">An account without roles may have been intentionally revoked. Student linkage is evidence for review, not authorization to restore access. No roles are assigned from this report.</div>
            <div class="row g-3 mb-6">
                @foreach(['All roleless accounts'=>$studentCount+$otherCount,'Student-linked'=>$studentCount,'Other accounts'=>$otherCount] as $label=>$count)
                    <div class="col-md-4"><div class="border rounded p-4"><div class="text-muted">{{ $label }}</div><div class="fs-2 fw-bold">{{ $count }}</div></div></div>
                @endforeach
            </div>
            <form method="GET" action="{{ route('settings.role-reconciliation') }}" class="d-flex gap-2 mb-4">
                <label for="category" class="visually-hidden">Account category</label><select id="category" name="category" class="form-select w-auto"><option value="">All accounts</option><option value="student" @selected(($filters['category'] ?? '') === 'student')>Student-linked</option><option value="other" @selected(($filters['category'] ?? '') === 'other')>Other accounts</option></select><button class="btn btn-primary">Filter</button>
            </form>
            <div class="table-responsive"><table class="table table-row-bordered align-middle"><thead><tr><th>Account</th><th>Student linkage</th><th>Direct permissions</th><th>Created</th><th>Review</th></tr></thead><tbody>
            @forelse($users as $user)
                <tr><td>{{ $user->name }} <span class="text-muted">#{{ $user->id }}</span><div>{{ $user->email }}</div></td><td>@if($user->student){{ $user->student->student_id }}<div>{{ $user->student->status }}</div>@else Not linked @endif</td><td>{{ $user->permissions->pluck('name')->implode(', ') ?: 'None' }}</td><td>{{ $user->created_at }}</td><td><span class="badge badge-light-warning">Manual review required</span></td></tr>
            @empty<tr><td colspan="5" class="text-center text-muted">No matching roleless accounts.</td></tr>@endforelse
            </tbody></table></div>{{ $users->links('pagination::bootstrap-5') }}
            <a href="{{ route('settings.users') }}" class="btn btn-light-primary">Open User Management</a>
        </div>
    </div>
</x-dashboard.default>
