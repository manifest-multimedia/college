<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

final class LocalTwoFactorChallenge
{
    public function required(User $user): bool
    {
        // A locally confirmed MFA requirement cannot be satisfied by the
        // provider identity response, which has no local MFA assertion.
        return $user->two_factor_confirmed_at !== null
            || (Features::enabled(Features::twoFactorAuthentication())
                && ! Fortify::confirmsTwoFactorAuthentication()
                && filled($user->two_factor_secret));
    }

    public function begin(Request $request, User $user, bool $remember = false): RedirectResponse
    {
        $request->session()->forget(['login.id', 'login.remember']);

        if (! Features::enabled(Features::twoFactorAuthentication()) || ! filled($user->two_factor_secret)) {
            return redirect()->route('login')->withErrors(['login'=>'Additional account verification is required. Contact your institution’s IT team.']);
        }

        // Use Fortify's ordinary, rate-limited challenge endpoint, not a new
        // custom verifier or an authenticated session before verifying MFA.
        $request->session()->regenerate();
        $request->session()->put(['login.id'=>$user->getKey(), 'login.remember'=>$remember]);
        TwoFactorAuthenticationChallenged::dispatch($user);

        return redirect()->route('two-factor.login');
    }
}
