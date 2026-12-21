<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\Authorization\UserAccess;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
class AuthorizationIntegrityTest extends TestCase
{
    public function createApplication() {
        $app = require dirname(__DIR__,2).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }
    protected function setUp(): void
    {
        parent::setUp();
        config(['authentication.authcentral.identity_namespace'=>'authorization-isolated-test', 'authentication.authcentral.api_url'=>'https://authcentral.example.test/api/v1/college/sso-identity']);
        // Fail closed: these tests create and modify accounts; never use a live DB.
        if (! app()->environment('testing')
            || DB::getDefaultConnection() !== 'mysql'
            || ! preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/', DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Authorization integrity tests require an isolated college test database.');
        }
    }

    public function test_existing_roles_and_revocations_survive_sso_and_audited_updates(): void {
        DB::beginTransaction();
        try {
            Role::firstOrCreate(['name'=>'Staff','guard_name'=>'web']);
            $role = Role::firstOrCreate(['name'=>'Synthetic access','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'synthetic access','guard_name'=>'web']);
            $user = User::factory()->create(['email'=>'synthetic-role-integrity@example.test']);
            app(UserAccess::class)->update($user, [$role->id], [$permission->id], 2);
            $auth = app(AuthenticationService::class);
            app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id, 1100);
            $identity = ['id'=>1100, 'name'=>'Synthetic', 'email'=>$user->email, 'status'=>'active'];
            $auth->createOrUpdateAuthCentralUser($identity, ['System']);
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            try { app(UserAccess::class)->update($user, [], [999999999], 2); $this->fail('Invalid permission accepted'); } catch (\DomainException) {}
            $this->assertTrue($user->fresh()->hasRole($role));
            app(UserAccess::class)->update($user, [], [], 2);
            $auth->createOrUpdateAuthCentralUser($identity, ['System']);
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->permissions->isEmpty());
            try {
                $auth->createOrUpdateAuthCentralUser(['id'=>1200,'name'=>'New synthetic','email'=>'synthetic-new-role@example.test','status'=>'active'], ['System']);
                $this->fail('Unprovisioned identity was automatically granted College access.');
            } catch (\DomainException) { $this->assertDatabaseMissing('users',['email'=>'synthetic-new-role@example.test']); }
            $this->assertSame(2, DB::table('authorization_change_logs')->where('user_id',$user->id)->count());
        } finally { DB::rollBack(); }
    }
    public function test_regular_login_does_not_restore_revoked_access(): void
    {
        DB::beginTransaction();
        try {
            $user = User::factory()->create(['email'=>'synthetic-regular-role@example.test','password'=>\Illuminate\Support\Facades\Hash::make('Synthetic-test-password')]);
            $this->post(route('regular.login'), ['email'=>$user->email,'password'=>'Synthetic-test-password'])->assertRedirect();
            $this->assertAuthenticatedAs($user);
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->permissions->isEmpty());
        } finally { DB::rollBack(); }
    }
    public function test_unavailable_authcentral_preserves_local_access(): void
    {
        DB::beginTransaction();
        try {
            $role = Role::firstOrCreate(['name'=>'Synthetic access','guard_name'=>'web']);
            $user = User::factory()->create(['email'=>'synthetic-outage@example.test']);
            app(UserAccess::class)->update($user, [$role->id], [], 2);
            $bridge = new class extends \App\Services\AuthCentralSyncBridgeService { public function isAvailable(): bool { return false; } };
            $this->assertFalse($bridge->syncRoleAssignments($user)['success']);
            $this->assertTrue($user->fresh()->hasRole($role));
        } finally { DB::rollBack(); }
    }

    public function test_role_editor_audits_changes_and_rolls_back_invalid_permissions(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create(['email'=>'synthetic-role-editor@example.test']);
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $role = Role::create(['name'=>'Synthetic editor role','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'synthetic editor permission','guard_name'=>'web']);
            $this->actingAs($admin);
            $component = \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)->call('editRole', $role->id)->set('selectedPermissions', [$permission->id])->call('saveRole');
            $this->assertTrue($role->fresh()->hasPermissionTo($permission));
            $this->assertSame(1, DB::table('role_permission_change_logs')->where('role_id',$role->id)->count());
            $component->call('editRole',$role->id)->set('name','Synthetic invalid rename')->set('selectedPermissions',[999999999])->call('saveRole');
            $this->assertSame('Synthetic editor role',$role->fresh()->name);
            $this->assertTrue($role->fresh()->hasPermissionTo($permission));
            $this->assertSame(1, DB::table('role_permission_change_logs')->where('role_id',$role->id)->count());
        } finally { DB::rollBack(); }
    }

    public function test_user_editor_updates_access_and_records_actor(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create(['email'=>'synthetic-user-editor@example.test']);
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $user = User::factory()->create(['email'=>'synthetic-edited-user@example.test']);
            $role = Role::firstOrCreate(['name'=>'Synthetic user editor role','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'synthetic user editor permission','guard_name'=>'web']);
            $this->actingAs($admin);
            $component = \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)->call('editUser',$user->id)->set('selectedRoles',[$role->id])->set('selectedPermissions',[$permission->id])->call('saveUser');
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $this->assertSame($admin->id, DB::table('authorization_change_logs')->where('user_id',$user->id)->value('actor_id'));
            $component->call('editUser',$user->id)->set('selectedRoles',[])->set('selectedPermissions',[])->call('saveUser');
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->permissions->isEmpty());
        } finally { DB::rollBack(); }
    }

    public function test_stale_user_and_role_editors_preserve_newer_access(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $user = User::factory()->create();
            $role = Role::create(['name'=>'Synthetic concurrent role','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'Synthetic concurrent permission','guard_name'=>'web']);
            $this->actingAs($admin);
            $a = \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)->call('editUser', $user->id);
            $b = \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)->call('editUser', $user->id);
            $a->set('selectedRoles', [$role->id])->call('saveUser');
            $b->set('selectedRoles', [])->call('saveUser');
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertSame(1, DB::table('authorization_change_logs')->where('user_id', $user->id)->count());
            $a = \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)->call('editRole', $role->id);
            $b = \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)->call('editRole', $role->id);
            $a->set('selectedPermissions', [$permission->id])->call('saveRole');
            $b->set('selectedPermissions', [])->call('saveRole');
            $this->assertTrue($role->fresh()->hasPermissionTo($permission));
            $this->assertSame(1, DB::table('role_permission_change_logs')->where('role_id', $role->id)->count());
        } finally { DB::rollBack(); }
    }
    public function test_audit_dashboard_is_restricted_and_filters_recorded_changes(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $ordinary = User::factory()->create();
            $role = Role::firstOrCreate(['name'=>'Synthetic audit target','guard_name'=>'web']);
            app(UserAccess::class)->update($ordinary, [$role->id], [], $admin->id);
            $this->actingAs($ordinary)->get(route('settings.authorization-audit'))->assertForbidden();
            $this->actingAs($admin)->get(route('settings.authorization-audit', ['type'=>'user','actor'=>$admin->id,'target'=>$ordinary->id]))->assertOk()->assertSee('Synthetic audit target')->assertSee('1 recorded changes');
            $this->get(route('settings.authorization-audit', ['type'=>'role','actor'=>$admin->id]))->assertOk()->assertSee('No recorded changes match these filters.');
        } finally { DB::rollBack(); }
    }
    public function test_authcentral_global_roles_never_change_and_credential_sync_requires_binding(): void
    {
        config(['authentication.method'=>'authcentral', 'database.connections.authcentral'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('authcentral');
        $remote = DB::connection('authcentral');
        $remote->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password TEXT, status TEXT, updated_at TEXT)');
        $remote->statement('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT)');
        $remote->statement('CREATE TABLE model_has_roles (role_id INTEGER, model_type TEXT, model_id INTEGER)');
        $user = User::factory()->create(['email'=>'synthetic-bound-sync@example.test','password'=>\Illuminate\Support\Facades\Hash::make('Synthetic-password')]);
        $role = Role::firstOrCreate(['name'=>'Staff','guard_name'=>'web']);
        $permission = Permission::firstOrCreate(['name'=>'Synthetic remote permission','guard_name'=>'web']);
        try {
            app(UserAccess::class)->update($user, [$role->id], [$permission->id], null);
            $remote->table('users')->insert(['id'=>1,'email'=>$user->email,'name'=>$user->name,'status'=>'active','password'=>\Illuminate\Support\Facades\Hash::make('Remote-original')]);
            $remote->table('roles')->insert(['id'=>1,'name'=>'Unrelated app role','guard_name'=>'web']);
            $remote->table('model_has_roles')->insert(['role_id'=>1,'model_type'=>User::class,'model_id'=>1]);
            $bridge = new \App\Services\AuthCentralSyncBridgeService;
            $this->assertSame('review_required',$bridge->syncCollegeUser($user, 'Synthetic-password')['action']);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Remote-original', $remote->table('users')->value('password')));
            app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id,1);
            $this->assertSame('stale',$bridge->syncCollegeUser($user, 'Older-password')['action']);
            DB::beginTransaction();
            $this->assertSame('skipped',$bridge->syncCollegeUser($user, 'Synthetic-password')['action']);
            DB::rollBack();
            $this->assertTrue($bridge->syncCollegeUser($user, 'Synthetic-password')['success']);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Synthetic-password', $remote->table('users')->value('password')));
            // Pilot suspension must also block the direct database bridge, not
            // only the incoming HTTP webhook.
            config(['authentication.password_sync.enabled'=>false]);
            $user->forceFill(['password'=>\Illuminate\Support\Facades\Hash::make('New-local-only')])->save();
            $this->assertSame('disabled',$bridge->syncCollegeUser($user, 'New-local-only')['action']);
            $this->assertFalse($bridge->acceptCurrentRemotePassword(1, $user->email, 'Synthetic-password'));
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Synthetic-password', $remote->table('users')->value('password')));
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('New-local-only', $user->fresh()->password));
            $user->forceFill(['password'=>\Illuminate\Support\Facades\Hash::make('Synthetic-password')])->save();
            config(['authentication.password_sync.enabled'=>true]);

            $this->assertSame('disabled',$bridge->syncRoleAssignments($user)['action']);
            app(UserAccess::class)->update($user, [], [$permission->id], null);
            $this->assertTrue($bridge->syncCollegeUser($user, 'Synthetic-password')['success']);
            $this->assertSame([1], $remote->table('model_has_roles')->pluck('role_id')->all());
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $remote->table('users')->where('id',1)->update(['status'=>'inactive']);
            $this->assertSame('review_required',$bridge->syncCollegeUser($user, 'Synthetic-password')['action']);
        } finally {
            DB::table('authorization_change_logs')->where('user_id',$user->id)->delete();
            DB::table('authcentral_identity_binding_logs')->where('user_id',$user->id)->delete();
            $user->delete();
            $permission->delete();
            DB::purge('authcentral');
        }
    }
    public function test_role_reconciliation_is_read_only_and_system_restricted(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $ordinary = User::factory()->create(['name'=>'Synthetic roleless reconciliation']);
            $this->actingAs($ordinary)->get(route('settings.role-reconciliation'))->assertForbidden();
            $this->actingAs($admin)->get(route('settings.role-reconciliation', ['category'=>'other']))->assertOk()->assertSee('Manual review required');
            $this->post(route('settings.role-reconciliation'))->assertStatus(405);
            $this->assertTrue($ordinary->fresh()->roles->isEmpty());
        } finally { DB::rollBack(); }
    }
    public function test_student_recovery_requires_approval_and_preserves_access_history(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $studentRole = Role::firstOrCreate(['name'=>'Student','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'Synthetic recovery permission','guard_name'=>'web']);
            $user = User::factory()->create();
            $user->givePermissionTo($permission);
            $student = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Recovery','student_id'=>'SYNTH/RECOVERY/001','email'=>$user->email,'user_id'=>$user->id,'status'=>'active']));
            $legacy = route('settings.role-reconciliation.recover', $user->id);
            $previewUrl = route('settings.role-reconciliation.preview');
            $approveUrl = route('settings.role-reconciliation.approve');
            $data = ['confirm'=>'1','reason'=>'Verified synthetic student entitlement'];
            $this->actingAs($user)->post($previewUrl,['users'=>[$user->id]])->assertForbidden();
            $this->actingAs($admin)->post($legacy,$data)->assertStatus(409);
            $student->updateQuietly(['status'=>'inactive']);
            $this->post($previewUrl,['users'=>[$user->id]])->assertStatus(409);
            $student->updateQuietly(['status'=>'active']);
            $this->post($previewUrl,['users'=>[$user->id]])->assertOk();
            $data['token'] = session('role_recovery_preview.token');
            $this->postJson($approveUrl,['reason'=>$data['reason'],'token'=>$data['token']])->assertUnprocessable();
            $this->post($approveUrl,$data)->assertRedirect(route('settings.role-reconciliation'));
            $this->assertTrue($user->fresh()->hasRole($studentRole));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $this->assertDatabaseHas('authorization_change_logs',['user_id'=>$user->id,'actor_id'=>$admin->id,'reason'=>$data['reason']]);
            $this->post($approveUrl,$data)->assertStatus(409);
            app(UserAccess::class)->update($user, [], [$permission->id], $admin->id);
            $this->post($previewUrl,['users'=>[$user->id]])->assertStatus(409);
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $other = User::factory()->create();
            $this->post($previewUrl,['users'=>[$other->id]])->assertStatus(409);
        } finally { DB::rollBack(); }
    }
    public function test_bulk_recovery_revalidates_preview_and_is_atomic(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            Role::firstOrCreate(['name'=>'Student','guard_name'=>'web']);
            $users = User::factory()->count(2)->create();
            foreach ($users as $i=>$user) $students[] = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Batch','student_id'=>'SYNTH/BATCH/'.$i,'email'=>$user->email,'user_id'=>$user->id,'status'=>'active']));
            $this->actingAs($admin)->post(route('settings.role-reconciliation.preview'),['users'=>$users->modelKeys()])->assertOk();
            $token = session('role_recovery_preview.token');
            $data = ['token'=>$token,'confirm'=>'1','reason'=>'Verified synthetic batch entitlement'];
            $students[1]->updateQuietly(['status'=>'inactive']);
            $this->post(route('settings.role-reconciliation.approve'),$data)->assertStatus(409);
            foreach ($users as $user) $this->assertTrue($user->fresh()->roles->isEmpty());
            $students[1]->updateQuietly(['status'=>'active']);
            $this->post(route('settings.role-reconciliation.preview'),['users'=>$users->modelKeys()])->assertOk();
            $data['token'] = session('role_recovery_preview.token');
            $this->post(route('settings.role-reconciliation.approve'),$data)->assertRedirect();
            foreach ($users as $user) $this->assertTrue($user->fresh()->hasRole('Student'));
            $this->assertSame(2, DB::table('authorization_change_logs')->whereIn('user_id',$users->modelKeys())->where('reason',$data['reason'])->count());
            $this->post(route('settings.role-reconciliation.approve'),$data)->assertStatus(409);
        } finally { DB::rollBack(); }
    }
    public function test_protected_system_accounts_and_role_deletion(): void
    {
        DB::beginTransaction();
        try {
            $system = Role::firstOrCreate(['name'=>'System','guard_name'=>'web']);
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'Administrator','guard_name'=>'web']));
            $target = User::factory()->create();
            $target->assignRole($system);
            $this->actingAs($admin);
            \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)
                ->call('confirmDelete',$target->id)->call('deleteUser');
            $this->assertTrue($target->fresh()->hasRole('System'));
            \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)
                ->call('confirmDelete',$system->id)->call('deleteRole');
            $this->assertNotNull($system->fresh());
            $custom = Role::create(['name'=>'Synthetic deletion','guard_name'=>'web']);
            \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)
                ->call('confirmDelete',$custom->id)->call('deleteRole');
            $this->assertNull($custom->fresh());
            $this->assertDatabaseHas('role_permission_change_logs',['role_id'=>$custom->id,'actor_id'=>$admin->id]);
        } finally { DB::rollBack(); }
    }
    public function test_administrative_boundary_rejects_escalation_and_allows_delegated_access(): void
    {
        DB::beginTransaction();
        try {
            $adminRole = Role::firstOrCreate(['name'=>'Administrator','guard_name'=>'web']);
            $superRole = Role::firstOrCreate(['name'=>'Super Admin','guard_name'=>'web']);
            $allowed = Permission::firstOrCreate(['name'=>'synthetic delegated permission','guard_name'=>'web']);
            $denied = Permission::firstOrCreate(['name'=>'synthetic restricted permission','guard_name'=>'web']);
            $actor = User::factory()->create();
            $actor->assignRole($adminRole);
            $actor->givePermissionTo($allowed);
            $target = User::factory()->create();
            $super = User::factory()->create();
            $super->assignRole($superRole);
            $custom = Role::create(['name'=>'Synthetic restricted role','guard_name'=>'web']);
            $custom->givePermissionTo($denied);
            $boundary = app(\App\Services\Authorization\AdminBoundary::class);
            $attempts = [
                fn () => $boundary->assertUser($actor, $target, [$superRole->id]),
                fn () => $boundary->assertUser($actor, $super),
                fn () => $boundary->assertUser($actor, $actor),
                fn () => $boundary->assertUser($actor, $target, [], [$denied->id]),
                fn () => $boundary->assertUser($actor, $target, [$custom->id]),
                fn () => $boundary->assertRole($actor, $superRole, $superRole->name, []),
                fn () => $boundary->assertRole($actor, null, 'Synthetic new role', [$denied->id]),
                fn () => $boundary->assertRole($actor, $custom, $custom->name, []),
            ];
            foreach ($attempts as $attempt) {
                try { $attempt(); $this->fail('Privilege escalation accepted'); }
                catch (\DomainException) { $this->addToAssertionCount(1); }
            }
            $boundary->assertUser($actor, $target, [], [$allowed->id]);
            $boundary->assertRole($actor, null, 'Synthetic delegated role', [$allowed->id]);
            $this->actingAs($actor);
            \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)
                ->call('editUser', $target->id)->set('selectedRoles', [$superRole->id])->call('saveUser');
            $this->assertFalse($target->fresh()->hasRole('Super Admin'));
            \Livewire\Livewire::test(\App\Livewire\Settings\UserManagement::class)
                ->call('confirmDelete', $super->id)->call('deleteUser');
            $this->assertNotNull($super->fresh());
            \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)
                ->call('editRole', $superRole->id)->set('selectedPermissions', [$allowed->id])->call('saveRole');
            $this->assertFalse($superRole->fresh()->hasPermissionTo($allowed));
        } finally { DB::rollBack(); }
    }

    public function test_verified_identity_binding_preserves_access_and_rejects_conflicts(): void
    {
        DB::beginTransaction();
        try {
            $first = User::factory()->create();
            $second = User::factory()->create();
            $role = Role::firstOrCreate(['name'=>'Staff','guard_name'=>'web']);
            $first->assignRole($role);
            $password = $first->password;
            $service = app(\App\Services\Authorization\AuthCentralIdentity::class);
            $service->bindVerified($first->id, 987654321);
            $service->bindVerified($first->id, 987654321);
            $this->assertSame($first->id, $service->resolve(987654321)->id);
            $this->assertSame(1, DB::table('authcentral_identity_binding_logs')->where('user_id',$first->id)->count());
            config(['authentication.authcentral.identity_namespace'=>'other-college']);
            $this->assertNull($service->resolve(987654321));
            config(['authentication.authcentral.identity_namespace'=>'authorization-isolated-test']);
            $this->assertTrue($first->fresh()->hasRole($role));
            $this->assertSame($password, $first->fresh()->password);
            foreach ([[$first->id,987654322],[$second->id,987654321],[$second->id,0]] as [$local,$external]) {
                try { $service->bindVerified($local,$external); $this->fail('Conflicting binding accepted'); }
                catch (\DomainException) { $this->addToAssertionCount(1); }
            }
            $this->assertNull($second->fresh()->authcentral_user_id);
            $this->assertNull($service->resolve(987654322));
            $first->syncRoles([]);
            $service->bindVerified($first->id, 987654321);
            $this->assertTrue($first->fresh()->roles->isEmpty());
        } finally { DB::rollBack(); }
    }

    public function test_permission_definitions_are_system_only_and_preserve_role_and_direct_grants(): void
    {
        DB::beginTransaction();
        try {
            $system = User::factory()->create();
            $system->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'Administrator','guard_name'=>'web']));
            $target = User::factory()->create();
            $role = Role::create(['name'=>'Synthetic definition holder','guard_name'=>'web']);
            $direct = Permission::create(['name'=>'synthetic.direct','guard_name'=>'web']);
            $inRole = Permission::create(['name'=>'synthetic.in-role','guard_name'=>'web']);
            $target->givePermissionTo($direct);
            $role->givePermissionTo($inRole);

            $this->actingAs($admin);
            \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                ->assertSee('Permission definitions are read-only')->call('editPermission',$direct->id)->assertForbidden();
            \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('confirmDelete',$direct->id)->assertForbidden();
            \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('savePermission')->assertForbidden();

            $this->actingAs($system);
            foreach ([$direct,$inRole] as $permission) {
                \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                    ->call('editPermission',$permission->id)->set('name','synthetic.renamed')->call('savePermission');
                $this->assertSame($permission->name,$permission->fresh()->name);
                \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                    ->call('editPermission',$permission->id)->set('guardName','api')->call('savePermission');
                $this->assertSame('web',$permission->fresh()->guard_name);
                \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                    ->call('confirmDelete',$permission->id)->call('deletePermission');
                $this->assertNotNull($permission->fresh());
                $this->assertSame(0,DB::table('permission_definition_change_logs')->where('permission_id',$permission->id)->count());
            }
            $this->assertTrue($target->fresh()->hasDirectPermission($direct));
            $this->assertTrue($role->fresh()->hasPermissionTo($inRole));
        } finally { DB::rollBack(); }
    }

    public function test_permission_listing_counts_direct_users_under_providerless_sanctum_guard(): void
    {
        DB::beginTransaction();
        try {
            $admin = User::factory()->create();
            $admin->assignRole(Role::firstOrCreate(['name'=>'Administrator','guard_name'=>'web']));
            $target = User::factory()->create();
            $permission = Permission::create(['name'=>'syntheticlisting.direct','guard_name'=>'web']);
            $target->givePermissionTo($permission);
            $role = Role::create(['name'=>'Synthetic listing role','guard_name'=>'web']);
            $role->givePermissionTo($permission);
            Permission::create(['name'=>'syntheticlisting.api','guard_name'=>'api']);
            for ($i = 0; $i < 11; $i++) {
                Permission::create(['name'=>'syntheticlisting.item'.$i,'guard_name'=>'web']);
            }
            $this->actingAs($admin, 'sanctum');
            $this->assertNull(config('auth.guards.sanctum.provider'));
            $this->get(route('settings.permissions'))->assertOk();
            $component = \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                ->set('search','syntheticlisting.')->assertSee('syntheticlisting.direct');
            $component->assertViewHas('permissions', function ($page) use ($permission) {
                $row = $page->getCollection()->firstWhere('id', $permission->id);
                return $page->total() === 13 && (int) $row?->users_count === 1 && (int) $row?->roles_count === 1;
            });
            $component->call('gotoPage',2)->assertViewHas('permissions', fn ($page) => $page->count() === 3);
            $component->set('categoryFilter','syntheticlisting')->set('search','syntheticlisting.api')
                ->assertViewHas('permissions', fn ($page) => $page->total() === 1 && (int) $page->first()->users_count === 0);
        } finally { DB::rollBack(); }
    }

    public function test_permission_definition_create_edit_and_delete_are_audited_and_stale_editors_rejected(): void
    {
        DB::beginTransaction();
        try {
            $system = User::factory()->create();
            $system->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $this->actingAs($system);
            \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)
                ->call('openModal')->set('category','Synthetic')->set('name','synthetic.audit-definition')->set('description','Initial')->call('savePermission');
            $permission = Permission::where('name','synthetic.audit-definition')->firstOrFail();
            $a = \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('editPermission',$permission->id);
            $b = \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('editPermission',$permission->id);
            $delete = \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('confirmDelete',$permission->id);
            $a->set('description','Updated')->call('savePermission');
            $b->set('description','Stale')->call('savePermission');
            $delete->call('deletePermission');
            $this->assertSame('Updated',$permission->fresh()->description);
            $this->assertSame(2,DB::table('permission_definition_change_logs')->where('permission_id',$permission->id)->where('actor_id',$system->id)->count());
            \Livewire\Livewire::test(\App\Livewire\Settings\PermissionsManagement::class)->call('confirmDelete',$permission->id)->call('deletePermission');
            $this->assertNull($permission->fresh());
            $this->assertSame(3,DB::table('permission_definition_change_logs')->where('permission_id',$permission->id)->where('actor_id',$system->id)->count());
            $this->get(route('settings.authorization-audit',['type'=>'permission','target'=>$permission->id]))->assertOk()->assertSee('synthetic.audit-definition');
        } finally { DB::rollBack(); }
    }

    public function test_last_system_account_cannot_be_removed_by_an_access_update(): void
    {
        DB::beginTransaction();
        try {
            $role = Role::firstOrCreate(['name'=>'System','guard_name'=>'web']);
            // Fixture is isolated and rolled back; force the one-System-account case.
            DB::table('model_has_roles')->where('role_id',$role->id)->delete();
            $first = User::factory()->create(); $first->assignRole($role);
            $access = app(UserAccess::class);
            try { $access->update($first,[],[],$first->id); $this->fail('Last System account removed'); }
            catch (\DomainException) { $this->addToAssertionCount(1); }
            $this->assertTrue($first->fresh()->hasRole($role));
            $this->assertSame(0,DB::table('authorization_change_logs')->where('user_id',$first->id)->count());
            $second = User::factory()->create(); $second->assignRole($role);
            $access->update($first,[],[],$second->id);
            $this->assertFalse($first->fresh()->hasRole($role));
            $this->assertTrue($second->fresh()->hasRole($role));
        } finally { DB::rollBack(); }
    }

    public function test_student_credential_reset_and_import_preserve_revocation(): void
    {
        DB::beginTransaction();
        try {
            $role = Role::firstOrCreate(['name'=>'Student','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'Synthetic credential permission','guard_name'=>'web']);
            $user = User::factory()->create(['email'=>'synthetic-reset@example.test']);
            app(UserAccess::class)->update($user, [$role->id], [$permission->id], null);
            app(UserAccess::class)->update($user, [], [$permission->id], null, 'Explicit revocation');
            $student = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Reset','email'=>$user->email,'student_id'=>'SYNTH/RESET/001','user_id'=>$user->id,'status'=>'active']));
            $bridge = new class extends \App\Services\AuthCentralSyncBridgeService {
                public function syncStudent(\App\Models\Student $student, string $plainPassword): array {
                    return ['success'=>false, 'action'=>'skipped'];
                }
            };
            $reset = new \App\Services\PasswordResetManagementService(null, $bridge);
            $this->assertTrue($reset->resetStudent($student, ['custom_password'=>'Synthetic-reset-123','channel'=>'none'])['success']);
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Synthetic-reset-123', $user->fresh()->password));
            $importer = new class(1, 1) extends \App\Imports\StudentImporter {
                public function provision(\App\Models\Student $student): void { $this->provisionStudentAccount($student); }
            };
            $importer->provision($student);
            app(UserAccess::class)->provisionNewStudent($user->fresh());
            $this->assertCount(0, $user->fresh()->roles);
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $this->assertSame(2, DB::table('authorization_change_logs')->where('user_id',$user->id)->count());

            $newStudent = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'New','email'=>'synthetic-new-import@example.test','student_id'=>'SYNTH/IMPORT/001','status'=>'active']));
            $importer->provision($newStudent);
            $this->assertTrue($newStudent->fresh()->user->hasRole($role));
            $this->assertDatabaseHas('authorization_change_logs',['user_id'=>$newStudent->fresh()->user_id,'reason'=>'Initial student account provisioning']);
        } finally { DB::rollBack(); }
    }

    public function test_sso_rejects_email_only_conflicting_inactive_and_replayed_callbacks(): void
    {
        DB::beginTransaction();
        try {
            $user = User::factory()->create();
            $original = $user->password;
            $role = Role::firstOrCreate(['name'=>'System','guard_name'=>'web']);
            $user->assignRole($role);
            $service = app(\App\Services\Authorization\AuthCentralIdentity::class);
            config(['authentication.method'=>'authcentral','authentication.authcentral.sso_signin_enabled'=>true]);
            $base = ['id'=>5500,'email'=>$user->email,'status'=>'active','name'=>'Synthetic','password'=>'Remote-injected-password'];
            $mock = new \GuzzleHttp\Handler\MockHandler(array_map(fn ($identity)=>new \GuzzleHttp\Psr7\Response(200, [], json_encode(['user'=>$identity])), [
                $base, array_merge($base,['id'=>5501]), array_merge($base,['status'=>'inactive']), $base,
            ]));
            $this->app->instance(\GuzzleHttp\Client::class,new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
            $state = str_repeat('c',64);
            $callback = route('auth.callback',['token'=>'synthetic-token','state'=>$state]);
            $this->get($callback)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->assertCount(4,$mock);
            $intent = ['authcentral_sso_state'=>['value'=>$state,'expires'=>now()->addMinutes(5)->timestamp]];
            $this->withSession($intent)->get($callback)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->assertNull($user->fresh()->authcentral_user_id);
            $service->bindVerified($user->id,5500);
            $this->withSession($intent)->get($callback)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->withSession($intent)->get($callback)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->withSession($intent)->get($callback)->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->assertSame($original,$user->fresh()->password);
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->get($callback)->assertRedirect(route('login'));
            $this->assertCount(0,$mock);
        } finally { DB::rollBack(); }
    }

    public function test_student_dual_proof_linking_is_explicit_and_keeps_existing_access(): void
    {
        DB::beginTransaction();
        try {
            config(['authentication.method'=>'authcentral','authentication.authcentral.sso_signin_enabled'=>true,'authentication.authcentral.login_url'=>'https://authcentral.example.test/login']);
            $user = User::factory()->create(['email'=>'synthetic-self-link@example.test','password'=>\Illuminate\Support\Facades\Hash::make('Local-secret')]);
            $role = Role::firstOrCreate(['name'=>'Student','guard_name'=>'web']);
            $user->assignRole($role);
            \App\Models\Student::withoutEvents(fn()=>\App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Link','email'=>$user->email,'user_id'=>$user->id,'student_id'=>'SYNTH/LINK/001','status'=>'active']));
            $this->actingAs($user)->post(route('authcentral.link.start'),['password'=>'wrong'])->assertSessionHasErrors('password');
            $this->assertNull($user->fresh()->authcentral_user_id);
            $response = $this->post(route('authcentral.link.start'),['password'=>'Local-secret'])->assertRedirect();
            parse_str(parse_url($response->headers->get('Location'),PHP_URL_QUERY),$params);
            $this->assertSame(64,strlen($params['state']));
            $mock = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200, [], json_encode(['user'=>['id'=>5502,'email'=>$user->email,'status'=>'active','email_verified_at'=>now()->toIso8601String()]])),
            ]);
            $this->app->instance(\GuzzleHttp\Client::class,new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
            $this->get(route('auth.callback',['token'=>'synthetic-token','state'=>$params['state']]))->assertRedirect(route('dashboard'));
            $this->assertSame(5502,(int)$user->fresh()->authcentral_user_id);
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertDatabaseHas('authcentral_identity_binding_logs',['user_id'=>$user->id,'method'=>'student-dual-proof']);
        } finally { DB::rollBack(); }
    }

    public function test_password_webhook_requires_correct_provider_binding_and_current_remote_password(): void
    {
        config(['authentication.method'=>'authcentral','authentication.password_sync.enabled'=>true,'authentication.password_sync.api_key'=>str_repeat('k',64),
            'database.connections.authcentral'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('authcentral');
        $remote = DB::connection('authcentral');
        $remote->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password TEXT, status TEXT)');
        DB::beginTransaction();
        try {
            $user = User::factory()->create();
            $old = $user->password;
            $remote->table('users')->insert(['id'=>5503,'email'=>$user->email,'password'=>\Illuminate\Support\Facades\Hash::make('Remote-current-password'),'status'=>'active']);
            $payload = ['email'=>$user->email,'password'=>'Remote-current-password','api_key'=>str_repeat('k',64),'authcentral_user_id'=>5503,'authcentral_issuer'=>'authorization-isolated-test','event'=>'password_changed'];
            $url = '/api/auth-sync/password';
            $this->postJson($url,array_diff_key($payload,['authcentral_user_id'=>true]))->assertUnprocessable();
            $this->postJson($url,$payload)->assertNotFound();
            $this->assertSame($old,$user->fresh()->password);
            app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id,5503);
            $this->postJson($url,array_merge($payload,['authcentral_issuer'=>'another-institution']))->assertForbidden();
            $this->postJson($url,array_merge($payload,['password'=>'Old-remote-password']))->assertNotFound();
            $this->assertSame($old,$user->fresh()->password);
            $this->postJson($url,$payload)->assertOk();
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Remote-current-password',$user->fresh()->password));
            $this->assertTrue($user->fresh()->roles->isEmpty());
            config(['authentication.method'=>'regular']);
            $this->postJson($url,$payload)->assertForbidden();
        } finally { DB::rollBack(); DB::purge('authcentral'); }
    }

    public function test_student_password_reset_rejects_existing_email_without_verified_link(): void
    {
        DB::beginTransaction();
        try {
            $user = User::factory()->create();
            $password = $user->password;
            $student = \App\Models\Student::withoutEvents(fn()=>\App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Mismatch','email'=>$user->email,'student_id'=>'SYNTH/MISMATCH/001','status'=>'active']));
            $result = app(\App\Services\PasswordResetManagementService::class)->resetStudent($student,['custom_password'=>'Unauthorized-reset','channel'=>'none']);
            $this->assertFalse($result['success']);
            $this->assertNull($student->fresh()->user_id);
            $this->assertSame($password,$user->fresh()->password);
        } finally { DB::rollBack(); }
    }

    public function test_http_sso_callback_preserves_revocation_and_rejects_external_redirect(): void
    {
        DB::beginTransaction();
        try {
            config(['authentication.method'=>'authcentral','authentication.authcentral.sso_signin_enabled'=>true]);
            $user = User::factory()->create();
            app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id, 12345);
            $mock = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200, [], json_encode(['response'=>['user'=>['id'=>12345,'email'=>$user->email,'name'=>$user->name,'status'=>'active'],'roles'=>['System']]])),
            ]);
            $this->app->instance(\GuzzleHttp\Client::class, new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
            $state = str_repeat('a',64);
            $this->withSession(['authcentral_sso_state'=>['value'=>$state,'expires'=>now()->addMinutes(5)->timestamp]])->get(route('auth.callback',['token'=>'synthetic-token','state'=>$state,'redirect_uri'=>'https://external.example']))->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->assertTrue($user->fresh()->roles->isEmpty());
        } finally { DB::rollBack(); }
    }

    public function test_local_two_factor_is_required_after_correct_regular_credentials(): void
    {
        DB::beginTransaction();
        try {
            $user = User::factory()->create(['password'=>\Illuminate\Support\Facades\Hash::make('Synthetic-local-password')]);
            $user->forceFill(['two_factor_secret'=>encrypt('JBSWY3DPEHPK3PXP'),'two_factor_recovery_codes'=>encrypt(json_encode(['synthetic-recovery-code'])),'two_factor_confirmed_at'=>now()])->save();
            $role = Role::firstOrCreate(['name'=>'Staff','guard_name'=>'web']);
            $user->assignRole($role);
            $this->post(route('regular.login'),['email'=>$user->email,'password'=>'Synthetic-local-password'])->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id',$user->id);
            $this->assertGuest();
            $this->post(route('two-factor.login'),['recovery_code'=>'synthetic-recovery-code'])->assertRedirect();
            $this->assertAuthenticatedAs($user);
            $this->assertTrue($user->fresh()->hasRole($role));
        } finally { DB::rollBack(); }
    }

    public function test_verified_sso_cannot_bypass_confirmed_local_two_factor(): void
    {
        DB::beginTransaction();
        try {
            config(['authentication.method'=>'authcentral','authentication.authcentral.sso_signin_enabled'=>true]);
            $user = User::factory()->create();
            $user->forceFill(['two_factor_secret'=>encrypt('JBSWY3DPEHPK3PXP'),'two_factor_recovery_codes'=>encrypt(json_encode(['synthetic-recovery-code'])),'two_factor_confirmed_at'=>now()])->save();
            app(\App\Services\Authorization\AuthCentralIdentity::class)->bindVerified($user->id,12346);
            $mock = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200,[],json_encode(['user'=>['id'=>12346,'email'=>$user->email,'status'=>'active']])),
            ]);
            $this->app->instance(\GuzzleHttp\Client::class,new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
            $state=str_repeat('f',64);
            $this->withSession(['authcentral_sso_state'=>['value'=>$state,'expires'=>now()->addMinutes(5)->timestamp]])
                ->get(route('auth.callback',['token'=>'synthetic-token','state'=>$state]))
                ->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id',$user->id)->assertSessionMissing('authcentral_sso_state');
            $this->assertGuest();
            $this->post(route('two-factor.login'),['recovery_code'=>'synthetic-recovery-code'])->assertRedirect();
            $this->assertAuthenticatedAs($user);
            $this->assertTrue($user->fresh()->roles->isEmpty());
        } finally { DB::rollBack(); }
    }
}
