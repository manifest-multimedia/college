<x-dashboard.default title="Role Reconciliation">
    <div class="card">
        <div class="card-header"><div class="card-title"><h3 class="fw-bold">Role Reconciliation</h3></div></div>
        <div class="card-body">
            @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
            @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
            <div class="alert alert-warning">An account without roles may have been intentionally revoked. Student linkage is evidence for review, not authorization to restore access. Only explicitly approved active student accounts may be recovered.</div>
            <div class="row g-3 mb-6">
                @foreach(['All roleless accounts'=>$studentCount+$otherCount,'Student-linked'=>$studentCount,'Other accounts'=>$otherCount] as $label=>$count)
                    <div class="col-md-4"><div class="border rounded p-4"><div class="text-muted">{{ $label }}</div><div class="fs-2 fw-bold">{{ $count }}</div></div></div>
                @endforeach
            </div>
            <form method="GET" action="{{ route('settings.role-reconciliation') }}" class="d-flex gap-2 mb-4">
                <label for="category" class="visually-hidden">Account category</label><select id="category" name="category" class="form-select w-auto"><option value="">All accounts</option><option value="student" @selected(($filters['category'] ?? '') === 'student')>Student-linked</option><option value="other" @selected(($filters['category'] ?? '') === 'other')>Other accounts</option></select><button class="btn btn-primary">Filter</button>
            </form>
            <form id="bulk-preview" method="POST" action="{{ route('settings.role-reconciliation.preview') }}">@csrf<button class="btn btn-primary mb-3">Preview selected recovery (up to 25)</button></form>
            <div class="table-responsive"><table class="table table-row-bordered align-middle"><thead><tr><th>Account</th><th>Student linkage</th><th>Direct permissions</th><th>Created</th><th>Review</th></tr></thead><tbody>
            @forelse($users as $user)
                <tr><td>@if($user->linkedStudents->count() === 1 && strtolower(trim($user->linkedStudents->first()->status)) === 'active')<input type="checkbox" form="bulk-preview" name="users[]" value="{{ $user->id }}" aria-label="Select {{ $user->name }}"> @endif{{ $user->name }} <span class="text-muted">#{{ $user->id }}</span><div>{{ $user->email }}</div></td><td>@if($user->linkedStudents->first()){{ $user->linkedStudents->first()->student_id }}<div>{{ $user->linkedStudents->first()->status }}</div>@else Not linked @endif</td><td>{{ $user->permissions->pluck('name')->implode(', ') ?: 'None' }}</td><td>{{ $user->created_at }}</td><td><span class="badge badge-light-warning">Manual review required</span>@if($user->linkedStudents->count() === 1 && strtolower(trim($user->linkedStudents->first()->status)) === 'active')<details class="mt-2"><summary>Review Student role recovery</summary><form method="POST" action="{{ route('settings.role-reconciliation.recover', $user->id) }}">@csrf<label>Reason<input class="form-control" name="reason" required minlength="10" maxlength="1000"></label><label class="d-block"><input type="checkbox" name="confirm" value="1" required> I verified entitlement to the Student role.</label><button class="btn btn-sm btn-primary">Restore Student role</button></form></details>@endif</td></tr>
            @empty<tr><td colspan="5" class="text-center text-muted">No matching roleless accounts.</td></tr>@endforelse
            </tbody></table></div>{{ $users->links('pagination::bootstrap-5') }}
            <a href="{{ route('settings.users') }}" class="btn btn-light-primary">Open User Management</a>
        </div>
    </div>
</x-dashboard.default>
