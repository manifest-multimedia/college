<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuthenticationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    protected AuthenticationService $authService;

    public function __construct(AuthenticationService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Show the password reset request form.
     *
     * @return \Illuminate\View\View|\Illuminate\Http\RedirectResponse
     */
    public function showLinkRequestForm()
    {
        if (! $this->recoveryAllowed()) {
            return redirect()->route('login')
                ->withErrors(['password_reset' => 'Password reset is only available for regular authentication.']);
        }

        return view('auth.forgot-password');
    }

    /**
     * Send a password reset link to the user.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function sendResetLinkEmail(Request $request)
    {
        if (! $this->recoveryAllowed()) {
            return redirect()->route('login')
                ->withErrors(['password_reset' => 'Password reset is only available for regular authentication.']);
        }

        $request->validate(['email' => 'required|email']);

        if ($this->authService->isAuthCentral()) {
            $this->throttlePilot($request);
            // Same response for unknown, ineligible and eligible accounts.
            $user = User::where('email', $request->email)->first();
            if ($user && $this->eligiblePilotUser($user)) {
                Password::sendResetLink(['id' => $user->id, 'email' => $user->email]);
            }

            return back()->with(['status' => 'If your account is eligible, a local password reset link will be sent.']);
        }

        $user = User::where('email', $request->email)->first();
        if ($user && $user->isAuthCentralUser()) {
            throw ValidationException::withMessages([
                'email' => ['This account uses AuthCentral authentication. Password reset is not available for AuthCentral accounts.'],
            ]);
        }

        // Attempt to send the password reset link
        $status = Password::sendResetLink(
            $request->only('email')
        );

        if ($status === Password::RESET_LINK_SENT) {
            Log::info('Password reset link sent', [
                'email' => $request->email,
                'ip' => $request->ip(),
            ]);

            return back()->with(['status' => __($status)]);
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }

    /**
     * Show the password reset form.
     *
     * @return \Illuminate\View\View|\Illuminate\Http\RedirectResponse
     */
    public function showResetForm(Request $request)
    {
        if (! $this->recoveryAllowed()) {
            return redirect()->route('login')
                ->withErrors(['password_reset' => 'Password reset is only available for regular authentication.']);
        }

        return view('auth.reset-password', ['request' => $request]);
    }

    /**
     * Reset the user's password.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function reset(Request $request)
    {
        if (! $this->recoveryAllowed()) {
            return redirect()->route('login')
                ->withErrors(['password_reset' => 'Password reset is only available for regular authentication.']);
        }

        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
        ]);

        if ($this->authService->isAuthCentral()) {
            $this->throttlePilot($request);
            // Serialize reset completion for the selected local user and verify
            // eligibility and the broker token again within the transaction.
            $status = DB::transaction(function () use ($request) {
                $user = User::where('email', $request->email)->lockForUpdate()->first();
                if (!$user || !$this->eligiblePilotUser($user)) {
                    return Password::INVALID_TOKEN;
                }
                return Password::reset([
                    'id' => $user->id,
                    'email' => $user->email,
                    'token' => $request->token,
                    'password' => $request->password,
                    'password_confirmation' => $request->password_confirmation,
                ], function (User $account, string $password) {
                    // Revoke remember-me credentials, never remove MFA or change
                    // the role/binding or synchronize this password externally.
                    $account->forceFill([
                        'password' => bcrypt($password),
                        'remember_token' => Str::random(60),
                    ])->save();
                    event(new \Illuminate\Auth\Events\PasswordReset($account));
                    Log::info('Reviewed pilot local password reset completed', ['user_id' => $account->id]);
                });
            });
            if ($status === Password::PASSWORD_RESET) {
                return redirect()->route('login')->with('status', __($status));
            }
            throw ValidationException::withMessages(['email' => [__(Password::INVALID_TOKEN)]]);
        }

        $user = User::where('email', $request->email)->first();
        if ($user && $user->isAuthCentralUser()) {
            Log::warning('AuthCentral user attempted password reset completion', [
                'email' => $request->email,
                'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => ['This account uses AuthCentral authentication. Password reset is not available for AuthCentral accounts.'],
            ]);
        }

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->password = bcrypt($password);
                $user->save();

                Log::info('Password reset completed', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                ]);
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', __($status));
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }

    private function recoveryAllowed(): bool
    {
        return $this->authService->isRegular()
            || ($this->authService->isAuthCentral()
                && config('authentication.authcentral.local_password_recovery_enabled') === true);
    }

    private function eligiblePilotUser(User $user): bool
    {
        // Independently approved local ID and exact verified email pairs.
        // An empty roster permits no self-service resets. Never infer eligibility
        // from an email match in the external provider or link an account here.
        $approved = array_map('trim', explode(',', (string)config('authentication.authcentral.local_password_recovery_roster', '')));
        if (!in_array($user->id.':'.$user->email, $approved, true)
            || $user->email_verified_at === null
            || $user->authcentral_user_id !== null || $user->authcentral_issuer !== null
            || $user->force_password_change
            || filled($user->two_factor_secret) || $user->two_factor_confirmed_at !== null
            || $user->permissions()->exists()) {
            return false;
        }

        // No email-only self-service recovery for privileged or roleless accounts.
        $roles = $user->getRoleNames()->all();
        if ($roles === ['Staff']) {
            return $user->linkedStudents()->doesntExist();
        }
        if ($roles !== ['Student']) {
            return false;
        }
        $students = $user->linkedStudents()->get();
        return $students->count() === 1 && $students->first()->isActive()
            && strcasecmp($students->first()->email ?? '', $user->email) === 0;
    }

    private function throttlePilot(Request $request): void
    {
        $keys = [
            'pilot-recovery:ip:'.hash('sha256', (string)$request->ip()),
            'pilot-recovery:account:'.hash('sha256', strtolower(trim((string)$request->email))),
        ];
        foreach ($keys as $key) {
            abort_if(RateLimiter::tooManyAttempts($key, 5), 429);
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, 60);
        }
    }
}
