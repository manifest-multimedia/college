<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthCentralAuthorizationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_authcentral_login_does_not_replace_college360_roles(): void
    {
        Role::firstOrCreate(['name' => 'System', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Staff', 'guard_name' => 'web']);

        $user = User::factory()->create(['email' => 'roles@example.test']);
        $user->assignRole('System');
        config(['authentication.authcentral.identity_namespace'=>'test-college']);
        app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id,900);

        app(AuthenticationService::class)->createOrUpdateAuthCentralUser([
            'id'=>900, 'status'=>'active',
            'name' => 'Updated by SSO',
            'email' => $user->email,
        ], ['Staff']);

        $this->assertTrue($user->fresh()->hasRole('System'));
        $this->assertFalse($user->fresh()->hasRole('Staff'));
    }

    public function test_first_time_authcentral_login_requires_review_and_does_not_provision_roles(): void
    {
        config(['authentication.authcentral.identity_namespace'=>'test-college']);
        $this->expectException(\DomainException::class);
        app(AuthenticationService::class)->createOrUpdateAuthCentralUser([
            'id'=>901, 'status'=>'active',
            'name'=>'New SSO User', 'email'=>'new-sso-user@example.test',
        ], ['System']);
    }
}
