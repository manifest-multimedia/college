<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CanteenSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['authentication.method' => 'regular']);
    }

    public function test_college_credentials_issue_scoped_session_and_logout_revokes_only_that_token(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        $other = $user->createToken('other', ['canteen:access'], now()->addHours(1));
        $login = $this->postJson('/api/v1/canteen/login', ['username' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('access', 'canteen_attendant');
        $token = $login->json('token');
        $this->assertSame(['canteen:access'], $user->tokens()->where('name', 'canteen-app')->first()->abilities);
        $this->withToken($token)->getJson('/api/v1/canteen/session')->assertOk()->assertJsonPath('user.id', $user->id);
        $this->withToken($token)->postJson('/api/v1/canteen/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
        // Clear Sanctum's cached guard between simulated requests.
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/canteen/session')->assertUnauthorized();
    }

    public function test_other_tokens_and_cookie_sessions_cannot_access_canteen(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        $token = $user->createToken('unrelated', ['other:access'])->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/canteen/session')->assertForbidden();
        app('auth')->forgetGuards();
        $this->actingAs($user, 'web')->withHeader('Authorization', '')->getJson('/api/v1/canteen/session')->assertForbidden();
        $this->withToken('invalid-token')->getJson('/api/v1/canteen/session')->assertForbidden();
    }

    public function test_email_linked_students_are_rejected_even_without_user_id(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        Student::create(['student_id' => 'PNMTC/DA/RGN/25/26/099', 'first_name' => 'Fictional', 'last_name' => 'Student', 'status' => 'active', 'email' => $user->email]);
        $this->postJson('/api/v1/canteen/login', ['username' => $user->email, 'password' => 'password'])->assertForbidden();
    }

    public function test_password_change_and_two_factor_accounts_require_college_review(): void
    {
        foreach (['force_password_change' => true, 'two_factor_confirmed_at' => now()] as $field => $value) {
            $user = User::factory()->create()->givePermissionTo('canteen.access');
            $user->forceFill([$field => $value])->save();
            $this->postJson('/api/v1/canteen/login', ['username' => $user->email, 'password' => 'password'])->assertForbidden();
        }
    }

    public function test_eligibility_is_rechecked_after_token_issue(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        $token = $user->createToken('canteen-app', ['canteen:access'], now()->addHours(1))->plainTextToken;
        $user->forceFill(['force_password_change' => true])->save();
        $this->withToken($token)->getJson('/api/v1/canteen/session')->assertForbidden();
    }

    public function test_roleless_and_unapproved_staff_are_denied(): void
    {
        $role = \Spatie\Permission\Models\Role::findOrCreate('Staff', 'web');
        foreach ([User::factory()->create(), User::factory()->create()->assignRole($role)] as $user) {
            $this->postJson('/api/v1/canteen/login', ['username' => $user->email, 'password' => 'password'])->assertForbidden();
        }
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_direct_and_inherited_permission_revocation_blocks_existing_tokens(): void
    {
        $role = \Spatie\Permission\Models\Role::findOrCreate('Canteen Attendant', 'web');
        $role->givePermissionTo('canteen.access');
        foreach ([User::factory()->create()->givePermissionTo('canteen.access'), User::factory()->create()->assignRole($role)] as $user) {
            $token = $user->createToken('canteen-app', ['canteen:access'], now()->addHour())->plainTextToken;
            app('auth')->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/canteen/session')->assertOk();
            if ($user->hasRole($role)) {
                $role->revokePermissionTo('canteen.access');
            } else {
                $user->revokePermissionTo('canteen.access');
            }
            app('auth')->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/canteen/session')->assertForbidden();
        }
    }

    public function test_authorization_service_permanently_revokes_canteen_tokens(): void
    {
        $permission = \Spatie\Permission\Models\Permission::findByName('canteen.access', 'web');
        $role = \Spatie\Permission\Models\Role::findOrCreate('Canteen Attendant', 'web');
        $role->givePermissionTo($permission);
        foreach ([false, true] as $inherited) {
            $user = User::factory()->create();
            $access = app(\App\Services\Authorization\UserAccess::class);
            $roles = $inherited ? [$role->id] : [];
            $permissions = $inherited ? [] : [$permission->id];
            $access->update($user, $roles, $permissions, null);
            $token = $user->createToken('canteen-app', ['canteen:access'], now()->addHour());
            $other = $user->createToken('other', ['other:access'], now()->addHour());
            $access->update($user, [], [], null);
            $access->update($user, $roles, $permissions, null);
            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
            $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
            app('auth')->forgetGuards();
            $this->withToken($token->plainTextToken)->getJson('/api/v1/canteen/session')->assertUnauthorized();
        }
    }

    public function test_role_editor_revokes_tokens_only_for_users_losing_access(): void
    {
        $permission = \Spatie\Permission\Models\Permission::findByName('canteen.access', 'web');
        $role = \Spatie\Permission\Models\Role::findOrCreate('Canteen Attendant', 'web');
        $role->givePermissionTo($permission);
        $actor = User::factory()->create()->assignRole(\Spatie\Permission\Models\Role::findOrCreate('System', 'web'));
        $loses = User::factory()->create()->assignRole($role);
        $retains = User::factory()->create()->assignRole($role)->givePermissionTo($permission);
        $old = $loses->createToken('canteen-app', ['canteen:access']);
        $keep = $retains->createToken('canteen-app', ['canteen:access']);
        $other = $loses->createToken('other', ['other:access']);
        $this->actingAs($actor);
        \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)
            ->call('editRole', $role->id)->set('selectedPermissions', [])->call('saveRole');
        $this->assertFalse($role->fresh()->hasPermissionTo($permission));
        $role->givePermissionTo($permission);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $old->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $keep->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $other->accessToken->id]);
    }

    public function test_default_role_seeder_does_not_grant_canteen_access(): void
    {
        \Spatie\Permission\Models\Role::query()->delete();
        \Spatie\Permission\Models\Permission::where('name', '!=', 'canteen.access')->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
        foreach (['System', 'Super Admin'] as $name) {
            $role = \Spatie\Permission\Models\Role::findByName($name, 'web');
            $this->assertFalse($role->hasPermissionTo('canteen.access'));
            $this->assertTrue($role->hasPermissionTo('view dashboard'));
        }
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        $token = $user->createToken('canteen-app', ['canteen:access'], now()->subMinute())->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/canteen/session')->assertUnauthorized();
    }

    public function test_request_id_replay_is_scoped_to_attendant_device_index_and_method(): void
    {
        $user = User::factory()->create()->givePermissionTo('canteen.access');
        $token = $user->createToken('canteen-app', ['canteen:access'], now()->addHours(1))->plainTextToken;
        $payload = ['index_number' => 'PNMTC/DA/RGN/25/26/999', 'verification_method' => 'manual', 'device_id' => 'test-device', 'client_request_id' => (string) Str::uuid()];
        $this->withToken($token)->postJson('/api/v1/canteen/verify', $payload)->assertOk()->assertJsonPath('replay', false);
        $this->withToken($token)->postJson('/api/v1/canteen/verify', $payload)->assertOk()->assertJsonPath('replay', true);
        foreach (['device_id' => 'other', 'index_number' => 'PNMTC/DA/RGN/25/26/888', 'verification_method' => 'ocr'] as $key => $value) {
            $this->withToken($token)->postJson('/api/v1/canteen/verify', array_replace($payload, [$key => $value]))->assertStatus(409);
        }
        app('auth')->forgetGuards();
        $other = User::factory()->create()->givePermissionTo('canteen.access')->createToken('canteen-app', ['canteen:access'], now()->addHours(1))->plainTextToken;
        $this->withToken($other)->postJson('/api/v1/canteen/verify', $payload)->assertStatus(409);
        $this->assertDatabaseCount('canteen_verifications', 1);
    }
}
