<x-dashboard.default title="Review Student Role Recovery">
<div class="card"><div class="card-body">
<h3>Review {{ count($rows) }} proposed Student role assignments</h3>
<p>Verify every account below. Existing direct permissions will be preserved. Approval expires after ten minutes; any changed account rejects the entire batch.</p>
<table class="table"><thead><tr><th>Account</th><th>Student ID</th><th>Proposed role</th></tr></thead><tbody>@foreach($rows as $row)<tr><td>{{ $row['name'] }} #{{ $row['id'] }}<div>{{ $row['email'] }}</div></td><td>{{ $row['student'] }}</td><td>Student</td></tr>@endforeach</tbody></table>
<form method="POST" action="{{ route('settings.role-reconciliation.approve') }}">@csrf<input type="hidden" name="token" value="{{ $token }}"><label class="form-label">Recovery justification<textarea name="reason" class="form-control" required minlength="10" maxlength="1000"></textarea></label><label class="d-block my-3"><input type="checkbox" name="confirm" value="1" required> I verified entitlement for every listed account.</label><button class="btn btn-primary">Approve recovery</button> <a class="btn btn-light" href="{{ route('settings.role-reconciliation') }}">Cancel</a></form>
</div></div>
</x-dashboard.default>
