<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function enablePilotRecovery(User ...$approved): void
    {
        config([
            'authentication.method' => 'authcentral',
            'authentication.authcentral.local_password_recovery_enabled' => true,
            'authentication.authcentral.local_password_recovery_roster' => implode(',', array_map(
                fn (User $user) => $user->id.':'.$user->email, $approved
            )),
            'authentication.password_sync.enabled' => false,
        ]);
        $this->withoutVite();
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'Staff', 'guard_name' => 'web']));
        return $user;
    }

    public function test_authcentral_local_recovery_is_disabled_by_default(): void
    {
        config([
            'authentication.method' => 'authcentral',
            'authentication.authcentral.local_password_recovery_enabled' => false,
        ]);
        $this->get('/forgot-password')->assertRedirect(route('login'));
        $this->post('/forgot-password', ['email' => 'any@example.test'])->assertRedirect(route('login'));
        $this->post('/reset-password', [])->assertRedirect(route('login'));
    }

    public function test_pilot_local_recovery_requires_explicit_approval_and_refuses_protected_accounts(): void
    {
        Notification::fake();
        $eligible = $this->staff();
        $unverified = $this->staff();
        $unverified->forceFill(['email_verified_at' => null])->save();
        $privileged = User::factory()->create();
        $privileged->assignRole(Role::firstOrCreate(['name' => 'System', 'guard_name' => 'web']));
        $bound = $this->staff();
        $bound->forceFill(['authcentral_issuer' => 'test-issuer', 'authcentral_user_id' => 101])->save();
        $notApproved = $this->staff();
        $partial = $this->staff();
        $partial->forceFill(['authcentral_user_id' => 102])->save();
        $mfa = $this->staff();
        $mfa->forceFill(['two_factor_secret' => encrypt('TEST-SECRET'), 'two_factor_confirmed_at' => now()])->save();
        $this->enablePilotRecovery($eligible, $unverified, $privileged, $bound, $partial, $mfa);

        $this->get('/forgot-password')->assertOk();
        $message = 'If your account is eligible, a local password reset link will be sent.';
        foreach ([$unverified, $privileged, $bound, $partial, $mfa, $notApproved] as $i => $blocked) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($i + 1)])
                ->post('/forgot-password', ['email' => $blocked->email])->assertSessionHas('status', $message);
            Notification::assertNotSentTo($blocked, ResetPassword::class);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.100'])
            ->post('/forgot-password', ['email' => 'unknown@example.test'])->assertSessionHas('status', $message);
        $this->post('/forgot-password', ['email' => $eligible->email])->assertSessionHas('status', $message);
        Notification::assertSentTo($eligible, ResetPassword::class);
    }

    public function test_pilot_local_reset_is_single_use_and_preserves_identity_and_permissions(): void
    {
        Notification::fake();
        $user = $this->staff();
        $this->enablePilotRecovery($user);
        $oldRemember = $user->remember_token;
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $token = Notification::sent($user, ResetPassword::class)->first()->token;
        $payload = ['token' => $token, 'email' => $user->email, 'password' => 'TestStrongPass123!', 'password_confirmation' => 'TestStrongPass123!'];
        $this->post('/reset-password', $payload)->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertTrue(Hash::check('TestStrongPass123!', $user->password));
        $this->assertNotSame($oldRemember, $user->remember_token);
        $this->assertNull($user->authcentral_user_id);
        $this->assertNull($user->authcentral_issuer);
        $this->assertSame(['Staff'], $user->getRoleNames()->all());
        $this->assertTrue($user->permissions->isEmpty());
        $this->post('/reset-password', $payload)->assertSessionHasErrors('email');
    }

    public function test_pilot_reset_rechecks_eligibility_after_a_token_was_issued(): void
    {
        $user = $this->staff();
        $this->enablePilotRecovery($user);
        $token = Password::broker()->createToken($user);
        $oldHash = $user->password;
        $user->forceFill(['authcentral_issuer' => 'test-issuer', 'authcentral_user_id' => 115])->save();
        $this->post('/reset-password', [
            'token' => $token, 'email' => $user->email, 'password' => 'TestStrongPass123!', 'password_confirmation' => 'TestStrongPass123!',
        ])->assertSessionHasErrors('email');
        $this->assertSame($oldHash, $user->fresh()->password);
    }

    public function test_pilot_recovery_request_is_rate_limited(): void
    {
        Notification::fake();
        $this->enablePilotRecovery();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => 'unknown@example.test'])->assertRedirect();
        }
        $this->post('/forgot-password', ['email' => 'unknown@example.test'])->assertStatus(429);
        Notification::assertNothingSent();
    }

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password updates are not enabled.');
        }

        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password updates are not enabled.');
        }

        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', [
            'email' => $user->email,
        ]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password updates are not enabled.');
        }

        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', [
            'email' => $user->email,
        ]);

        Notification::assertSentTo($user, ResetPassword::class, function (object $notification) {
            $response = $this->get('/reset-password/'.$notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password updates are not enabled.');
        }

        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', [
            'email' => $user->email,
        ]);

        Notification::assertSentTo($user, ResetPassword::class, function (object $notification) use ($user) {
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response->assertSessionHasNoErrors();

            return true;
        });
    }
}
