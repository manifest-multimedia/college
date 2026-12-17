<x-backend.auth title="Link AuthCentral" description="Verify your account to enable single sign-on.">
    <div class="px-4 mx-auto">
        <p>Link your existing College account to AuthCentral. Enter your College password, then sign in to AuthCentral with your verified institutional email.</p>
        <p>Only eligible student accounts can link themselves. Other accounts must be verified by your institution’s IT team. Your roles and permissions will not change.</p>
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
