<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RegularLoginAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_roleless_login_does_not_grant_roles(): void
    {
        config(['authentication.method'=>'authcentral']);
        Role::findOrCreate('Staff', 'web');
        $user = User::factory()->create();
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertCount(0, $user->fresh()->roles);
    }

    public function test_existing_entitlements_are_preserved(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Lecturer','web'));
        $user->givePermissionTo(Permission::findOrCreate('test.direct','web'));
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['Lecturer'], $user->fresh()->getRoleNames()->all());
        $this->assertSame(['test.direct'], $user->fresh()->getDirectPermissions()->pluck('name')->all());
    }

    public function test_confirmed_mfa_requires_challenge_before_authentication(): void
    {
        $user = User::factory()->create(['two_factor_secret'=>encrypt('synthetic-secret'),'two_factor_confirmed_at'=>now()]);
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id',$user->id);
        $this->assertGuest();
    }

    public function test_forced_password_change_blocks_dashboard(): void
    {
        $user = User::factory()->create(['force_password_change'=>true]);
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertRedirect(route('password.force-change'));
    }

    public function test_invalid_password_does_not_authenticate(): void
    {
        $user = User::factory()->create();
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'invalid'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
    public function test_recovery_code_completes_mfa_without_granting_roles(): void
    {
        $user = User::factory()->create(['two_factor_secret'=>encrypt('synthetic-secret'),'two_factor_recovery_codes'=>encrypt(json_encode(['synthetic-recovery-code'])),'two_factor_confirmed_at'=>now()]);
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['recovery_code'=>'synthetic-recovery-code'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertCount(0, $user->fresh()->roles);
    }

    public function test_regular_login_is_rate_limited(): void
    {
        $user = User::factory()->create();
        for ($i=0; $i<5; $i++) {
            $this->post('/regular-login', ['email'=>$user->email,'password'=>'invalid'])->assertSessionHasErrors('email');
        }
        $this->post('/regular-login', ['email'=>$user->email,'password'=>'password'])->assertStatus(429);
        $this->assertGuest();
    }
}
