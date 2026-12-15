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
    public function test_existing_roles_and_revocations_survive_sso_and_audited_updates(): void {
        $this->assertSame('college_acceptance_1214_v2', DB::connection()->getDatabaseName());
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
        $this->assertSame('college_acceptance_1214_v2', DB::connection()->getDatabaseName());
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
        $this->assertSame('college_acceptance_1214_v2', DB::connection()->getDatabaseName());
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

}
