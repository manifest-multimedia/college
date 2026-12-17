<x-backend.auth title="Link AuthCentral" description="Verify your account to enable single sign-on.">
    <div class="px-4 mx-auto">
        <p>Link your existing College account to AuthCentral. Enter your College password, then sign in to AuthCentral with your verified institutional email.</p>
        <p>Eligible students may link themselves. If institutional identity review is enabled, other eligible accounts can submit proof for independent System review. Accounts requiring a password change or local MFA verification must contact IT. Your roles and permissions will not change.</p>
        @if ($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        <form method="POST" action="{{ route('authcentral.link.start') }}">
            @csrf
            <label for="password" class="form-label">College password</label>
            <input id="password" name="password" type="password" class="form-control mb-3" autocomplete="current-password" required>
            <button type="submit" class="btn btn-primary w-100">Verify and continue to AuthCentral</button>
        </form>
        <a href="{{ route('dashboard') }}" class="d-block mt-3">Return to College</a>
    </div>
</x-backend.auth>
