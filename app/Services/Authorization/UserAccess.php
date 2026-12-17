<?php
namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class UserAccess
{
    public function update(User $user, array $roles, array $permissions, ?int $actorId, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $roles, $permissions, $actorId, $reason) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $before = $this->snapshot($locked);
            $hadCanteen = $locked->checkPermissionTo('canteen.access', 'web');
            $roleModels = Role::where('guard_name', 'web')->whereIn('id', $roles)->orderBy('id')->lockForUpdate()->get();
            $permissionModels = Permission::where('guard_name', 'web')->whereIn('id', $permissions)->orderBy('id')->lockForUpdate()->get();
            if ($roleModels->count() !== count(array_unique($roles)) || $permissionModels->count() !== count(array_unique($permissions))) {
                throw new \DomainException('Invalid role or permission selection.');
            }
            if (in_array('System',$before['roles'],true) && ! $roleModels->contains('name','System')) {
                $system = Role::where('guard_name','web')->where('name','System')->lockForUpdate()->firstOrFail();
                if (! DB::table('model_has_roles')->where('role_id',$system->id)->where('model_type',User::class)
                    ->where('model_id','<>',$locked->id)->lockForUpdate()->exists()) {
                    throw new \DomainException('The last System account cannot lose its System role.');
                }
            }
            $locked->syncRoles($roleModels);
            $locked->syncPermissions($permissionModels);
            $locked->unsetRelation('roles')->unsetRelation('permissions');
            if ($hadCanteen && ! $locked->checkPermissionTo('canteen.access', 'web')) {
                $locked->tokens()->whereJsonContains('abilities', 'canteen:access')->delete();
            }
            $after = $this->snapshot($locked);
            if ($before !== $after) {
                DB::table('authorization_change_logs')->insert(['actor_id'=>$actorId,'user_id'=>$locked->id,'before'=>json_encode($before, JSON_THROW_ON_ERROR),'after'=>json_encode($after, JSON_THROW_ON_ERROR),'created_at'=>now(),'reason'=>$reason]);
            }
        });
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    /** Initial entitlement is granted only during creation, never when reusing an account. */
    public function provisionNewStudent(User $user): void
    {
        if (! $user->wasRecentlyCreated) {
            return;
        }
        DB::transaction(function () use ($user) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->roles()->exists() || DB::table('authorization_change_logs')->where('user_id', $locked->id)->exists()) {
                return;
            }
            $role = Role::where('guard_name', 'web')->where('name', 'Student')->firstOrFail();
            $this->update($locked, [$role->id], $locked->permissions()->pluck('permissions.id')->all(), auth()->id(), 'Initial student account provisioning');
        });
        $user->unsetRelation('roles');
    }

    private function snapshot(User $user): array
    {
        return ['roles'=>$user->roles()->orderBy('name')->pluck('name')->all(), 'permissions'=>$user->permissions()->orderBy('name')->pluck('name')->all()];
    }
}
