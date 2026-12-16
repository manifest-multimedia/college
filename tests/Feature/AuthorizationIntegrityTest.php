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
            $auth->createOrUpdateAuthCentralUser(['name'=>'Synthetic','email'=>$user->email], ['System']);
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            try { app(UserAccess::class)->update($user, [], [999999999], 2); $this->fail('Invalid permission accepted'); } catch (\DomainException) {}
            $this->assertTrue($user->fresh()->hasRole($role));
            app(UserAccess::class)->update($user, [], [], 2);
            $auth->createOrUpdateAuthCentralUser(['name'=>'Synthetic','email'=>$user->email], ['System']);
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->permissions->isEmpty());
            $new = $auth->createOrUpdateAuthCentralUser(['name'=>'New synthetic','email'=>'synthetic-new-role@example.test'], ['System']);
            $this->assertTrue($new->fresh()->hasRole('Staff'));
            $this->assertFalse($new->fresh()->hasRole('System'));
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
    public function test_authcentral_database_projection_preserves_local_authority(): void
    {
        config(['authentication.method'=>'authcentral', 'database.connections.authcentral'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('authcentral');
        $remote = DB::connection('authcentral');
        $remote->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password TEXT, status TEXT, student_id TEXT, phone TEXT, updated_at TEXT)');
        $remote->statement('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT)');
        $remote->statement('CREATE TABLE model_has_roles (role_id INTEGER, model_type TEXT, model_id INTEGER)');
        DB::beginTransaction();
        try {
            $user = User::factory()->create();
            $role = Role::firstOrCreate(['name'=>'Synthetic remote mapping','guard_name'=>'web']);
            $permission = Permission::firstOrCreate(['name'=>'Synthetic remote permission','guard_name'=>'web']);
            app(UserAccess::class)->update($user, [$role->id], [$permission->id], null);
            $remote->table('users')->insert(['id'=>1,'email'=>$user->email,'name'=>$user->name,'status'=>'inactive']);
            $remote->table('roles')->insert(['id'=>1,'name'=>'Staff','guard_name'=>'web']);
            $remote->table('model_has_roles')->insert(['role_id'=>1,'model_type'=>User::class,'model_id'=>1]);
            $bridge = new \App\Services\AuthCentralSyncBridgeService;
            $this->assertFalse($bridge->syncCollegeUser($user, 'Synthetic-password')['success']);
            $this->assertSame([1], $remote->table('model_has_roles')->pluck('role_id')->all());
            $this->assertSame('inactive', $remote->table('users')->value('status'));
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Synthetic-password', $remote->table('users')->value('password')));
            $this->assertTrue($user->fresh()->hasRole($role));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $remote->table('roles')->insert(['id'=>2,'name'=>$role->name,'guard_name'=>'web']);
            $this->assertTrue($bridge->syncRoleAssignments($user)['success']);
            $this->assertSame([2], $remote->table('model_has_roles')->pluck('role_id')->all());
            app(UserAccess::class)->update($user, [], [], null);
            $this->assertTrue($bridge->syncCollegeUser($user, 'Another-synthetic-password')['success']);
            $this->assertSame(0, $remote->table('model_has_roles')->count());
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $this->assertTrue($user->fresh()->permissions->isEmpty());
        } finally { DB::rollBack(); DB::purge('authcentral'); }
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
            $student = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Recovery','student_id'=>'SYNTH/RECOVERY/001','user_id'=>$user->id,'status'=>'active']));
            $url = route('settings.role-reconciliation.recover', $user->id);
            $data = ['confirm'=>'1','reason'=>'Verified synthetic student entitlement'];
            $this->actingAs($user)->post($url,$data)->assertForbidden();
            $this->actingAs($admin)->postJson($url,['reason'=>$data['reason']])->assertUnprocessable();
            $student->updateQuietly(['status'=>'inactive']);
            $this->post($url,$data)->assertStatus(409);
            $student->updateQuietly(['status'=>'active']);
            $this->post($url,$data)->assertRedirect(route('settings.role-reconciliation'));
            $this->assertTrue($user->fresh()->hasRole($studentRole));
            $this->assertTrue($user->fresh()->hasDirectPermission($permission));
            $this->assertDatabaseHas('authorization_change_logs',['user_id'=>$user->id,'actor_id'=>$admin->id,'reason'=>$data['reason']]);
            $this->post($url,$data)->assertStatus(409);
            app(UserAccess::class)->update($user, [], [$permission->id], $admin->id);
            $this->post($url,$data)->assertStatus(409);
            $this->assertTrue($user->fresh()->roles->isEmpty());
            $other = User::factory()->create();
            $this->post(route('settings.role-reconciliation.recover',$other->id),$data)->assertStatus(409);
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
            foreach ($users as $i=>$user) $students[] = \App\Models\Student::withoutEvents(fn () => \App\Models\Student::create(['first_name'=>'Synthetic','last_name'=>'Batch','student_id'=>'SYNTH/BATCH/'.$i,'user_id'=>$user->id,'status'=>'active']));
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

    public function test_http_sso_callback_preserves_revocation_and_rejects_external_redirect(): void
    {
        DB::beginTransaction();
        try {
            $user = User::factory()->create();
            $mock = new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200, [], json_encode(['response'=>['user'=>['email'=>$user->email,'name'=>$user->name],'roles'=>['System']]])),
            ]);
            $this->app->instance(\GuzzleHttp\Client::class, new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
            $this->get(route('auth.callback',['token'=>'synthetic-token','redirect_uri'=>'https://external.example']))->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->assertTrue($user->fresh()->roles->isEmpty());
        } finally { DB::rollBack(); }
    }
}
