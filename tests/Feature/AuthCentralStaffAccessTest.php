<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\Authorization\AuthCentralIdentity;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AuthCentralStaffAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || ! preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/', DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Requires isolated authorization MySQL database.');
        }

        DB::beginTransaction();
        config([
            'authentication.method' => 'authcentral',
            'authentication.password_sync.enabled' => true,
            'authentication.authcentral.identity_namespace' => 'staff-test',
            'authentication.authcentral.sso_signin_enabled' => true,
            'authentication.authcentral.login_url' => 'https://authcentral.example.test/login',
            'authentication.authcentral.api_url' => 'https://authcentral.example.test/api/v1/college/sso-identity',
            'auth.providers.users.driver' => 'college-authcentral',
            'database.connections.authcentral' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        Auth::forgetGuards();
        DB::purge('authcentral');
        DB::connection('authcentral')->statement(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, status TEXT, email_verified_at TEXT, password TEXT, two_factor_secret TEXT, two_factor_confirmed_at TEXT)'
        );
    }

    protected function tearDown(): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('authcentral');
        parent::tearDown();
    }

    private function staff(string $role = 'Staff'): User
    {
        $user = User::factory()->create(['password' => Hash::make('local-old-password')]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function provider(User $user, int $id = 900, array $overrides = []): array
    {
        $identity = ['id' => $id, 'email' => $user->email, 'status' => 'active', 'email_verified_at' => now()->toIso8601String()];
        DB::connection('authcentral')->table('users')->insert(array_merge($identity, [
            'password' => Hash::make('central-password'),
        ], $overrides));

        return array_merge($identity, array_intersect_key($overrides, $identity));
    }

    private function ssoCallback(array $identity): TestResponse
    {
        $state = str_repeat('a', 64);
        $mock = new MockHandler([new Response(200, [], json_encode(['user' => $identity]))]);
        $this->app->instance(Client::class, new Client(['handler' => HandlerStack::create($mock)]));

        return $this->withSession(['authcentral_sso_state' => ['value' => $state, 'expires' => now()->addMinutes(5)->timestamp]])
            ->get(route('auth.callback', ['token' => 'synthetic-token', 'state' => $state]));
    }

    public function test_approved_staff_sso_restores_same_account_and_regular_password_without_manual_linking(): void
    {
        $staff = $this->staff('System');
        $permission = Permission::firstOrCreate(['name' => 'synthetic staff grant', 'guard_name' => 'web']);
        $staff->givePermissionTo($permission);
        $identity = $this->provider($staff);
        config(['authentication.authcentral.legacy_staff_roster' => $staff->id.':900']);

        $this->ssoCallback(array_merge($identity, ['roles' => ['Student']]))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($staff);
        $this->assertSame(900, (int) $staff->fresh()->authcentral_user_id);
        $this->assertSame('staff-test', $staff->fresh()->authcentral_issuer);
        $this->assertSame(['System'], $staff->fresh()->getRoleNames()->all());
        $this->assertTrue($staff->fresh()->hasDirectPermission($permission));
        $this->assertTrue(Hash::check('central-password', $staff->fresh()->password));
        $this->assertDatabaseHas('authcentral_identity_binding_logs', [
            'user_id' => $staff->id, 'external_id' => 900, 'method' => 'institution-approved-staff-roster',
        ]);

        Auth::logout();
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-password'])->assertRedirect();
        $this->assertAuthenticatedAs($staff);
        Auth::logout();

        // Provider changes take effect even if the webhook was missed.
        DB::connection('authcentral')->table('users')->where('id', 900)->update(['password' => Hash::make('central-new-password')]);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-new-password'])->assertRedirect();
        $this->assertAuthenticatedAs($staff);
        $this->assertTrue(Hash::check('central-new-password', $staff->fresh()->password));
    }

    public function test_unapproved_or_unverified_identities_never_bind(): void
    {
        $staff = $this->staff();
        $identity = $this->provider($staff);
        $auth = app(AuthenticationService::class);
        foreach ([
            [$identity, ''],
            [array_merge($identity, ['email_verified_at' => null]), $staff->id.':900'],
            [array_merge($identity, ['email' => 'different@example.test']), $staff->id.':900'],
            [array_merge($identity, ['status' => 'inactive']), $staff->id.':900'],
            [$identity, $staff->id.':901'],
            [$identity, $staff->id.':900,'.$staff->id.':901'],
        ] as [$candidate, $roster]) {
            config(['authentication.authcentral.legacy_staff_roster' => $roster]);
            try {
                $auth->createOrUpdateAuthCentralUser($candidate);
                $this->fail('Unapproved or invalid identity accepted.');
            } catch (\DomainException) {
                $this->assertNull($staff->fresh()->authcentral_user_id);
            }
        }
        $this->assertDatabaseMissing('authcentral_identity_binding_logs', ['user_id' => $staff->id]);
        $this->assertTrue(Hash::check('local-old-password', $staff->fresh()->password));
    }

    public function test_student_or_conflicting_binding_cannot_be_enrolled_as_staff(): void
    {
        $student = $this->staff('Student');
        $identity = $this->provider($student);
        config(['authentication.authcentral.legacy_staff_roster' => $student->id.':900']);
        $this->ssoCallback($identity)->assertRedirect(route('login'));
        $this->assertNull($student->fresh()->authcentral_user_id);

        $staff = $this->staff();
        $other = $this->staff();
        $identity = $this->provider($staff, 901);
        app(AuthCentralIdentity::class)->bindVerified($other->id, 901);
        config(['authentication.authcentral.legacy_staff_roster' => $staff->id.':901']);
        $this->ssoCallback($identity)->assertRedirect(route('login'));
        $this->assertNull($staff->fresh()->authcentral_user_id);
        $this->assertGuest();
    }

    public function test_regular_login_retains_local_mfa_and_rejects_provider_mfa_or_suspension(): void
    {
        $staff = $this->staff();
        $identity = $this->provider($staff);
        config(['authentication.authcentral.legacy_staff_roster' => $staff->id.':900']);
        $this->ssoCallback($identity)->assertRedirect(route('dashboard'));
        Auth::logout();

        $remote = DB::connection('authcentral')->table('users')->where('id', 900);
        $remote->update(['two_factor_secret' => 'configured', 'two_factor_confirmed_at' => now()]);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $remote->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'status' => 'inactive']);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $remote->update(['status' => 'active']);
        $staff->forceFill(['two_factor_secret' => encrypt('test-secret'), 'two_factor_confirmed_at' => now()])->save();
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'central-password'])
            ->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id', $staff->id);
        $this->assertGuest();
    }

    public function test_fortify_endpoint_rejects_stale_local_passwords_and_unavailable_provider(): void
    {
        $staff = $this->staff();
        $identity = $this->provider($staff);
        config(['authentication.authcentral.legacy_staff_roster' => $staff->id.':900']);
        $this->ssoCallback($identity)->assertRedirect(route('dashboard'));
        Auth::logout();

        DB::connection('authcentral')->table('users')->where('id', 900)->update([
            'password' => Hash::make('changed-central-password'),
        ]);
        $this->post('/login', ['email' => $staff->email, 'password' => 'central-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $staff->email, 'password' => 'changed-central-password'])->assertRedirect();
        $this->assertAuthenticatedAs($staff);
        Auth::logout();
        DB::purge('authcentral');
        config(['database.connections.authcentral' => ['driver' => 'invalid-provider']]);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'changed-central-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_unmatched_staff_and_regular_institutions_keep_existing_local_login(): void
    {
        $staff = $this->staff();
        config(['authentication.authcentral.legacy_staff_roster' => '999999:901']);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'local-old-password'])->assertRedirect();
        $this->assertAuthenticatedAs($staff);
        Auth::logout();
        config(['authentication.method' => 'regular', 'authentication.authcentral.legacy_staff_roster' => $staff->id.':900']);
        $this->post(route('regular.login'), ['email' => $staff->email, 'password' => 'local-old-password'])->assertRedirect();
        $this->assertAuthenticatedAs($staff);
    }
}
