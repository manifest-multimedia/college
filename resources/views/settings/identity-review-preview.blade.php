<x-dashboard.default title="Identity Review Preview">
    <div class="card"><div class="card-header"><div class="card-title"><h3 class="fw-bold">Review identity request #{{ $record->id }}</h3></div></div>
        <div class="card-body">
            @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
            <div class="row g-4 mb-5">
                <div class="col-md-6"><h4>Local account</h4>
                    @if($target)<p class="mb-2">{{ $target->name }} · #{{ $target->id }}</p><p class="mb-2">{{ $target->email }}</p>
                    <p><strong>Roles:</strong> {{ $target->getRoleNames()->implode(', ') ?: 'None' }}</p>
                    <p><strong>Direct permissions:</strong> {{ $target->permissions()->orderBy('name')->pluck('name')->implode(', ') ?: 'None' }}</p>
                    <p><strong>Effective permissions:</strong> {{ $target->getAllPermissions()->pluck('name')->sort()->implode(', ') ?: 'None' }}</p>
                    @else<p>Account no longer exists.</p>@endif
                </div>
                <div class="col-md-6"><h4>Verified provider proof</h4><p>{{ $record->issuer }} · External ID #{{ $record->external_id }}</p>
                    <p>Proof created: {{ $record->created_at }}<br>Expires: {{ $record->expires_at }}</p>
                    <p><strong>Status:</strong> {{ ucfirst($record->status) }}</p>
                    @if($target)<p><strong>Proposed change:</strong> link the local account to this provider ID only. No role, permission or password changes.</p>@endif
                </div>
            </div>
            @unless($matches)<div class="alert alert-warning">The proof is expired, stale or no longer eligible. It cannot be approved. Request fresh verification or reject this request.</div>@endunless
            @unless($enabled)<div class="alert alert-warning">Identity review decisions are disabled.</div>@endunless
            @if($enabled && $record->status === 'pending')
                <form method="POST" action="{{ route('settings.institutional-reconciliation.decide',$record->id) }}">@csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <label class="form-label" for="decision">Decision</label><select id="decision" name="decision" class="form-select mb-3"><option value="reject">Reject / close</option>@if($matches)<option value="approve">Approve identity link only</option>@endif</select>
                    <label class="form-label" for="reason">Justification (do not include credentials or sensitive documents)</label><textarea id="reason" name="reason" class="form-control mb-3" required minlength="10" maxlength="1000"></textarea>
                    <label class="form-label" for="password">Your current College password</label><input id="password" type="password" name="password" class="form-control mb-3" autocomplete="current-password" required>
                    <label class="form-check mb-3"><input type="checkbox" name="confirm" value="1" required class="form-check-input"> I independently reviewed this account and the proposed identity link.</label>
                    <button class="btn btn-primary">Record decision</button>
                </form>
            @endif
            <a href="{{ route('settings.institutional-reconciliation') }}" class="btn btn-light mt-3">Return to reconciliation</a>
        </div>
    </div>
</x-dashboard.default>
