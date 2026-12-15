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
            $roleModels = Role::where('guard_name', 'web')->whereIn('id', $roles)->orderBy('id')->lockForUpdate()->get();
            $permissionModels = Permission::where('guard_name', 'web')->whereIn('id', $permissions)->get();
            if ($roleModels->count() !== count(array_unique($roles)) || $permissionModels->count() !== count(array_unique($permissions))) {
                throw new \DomainException('Invalid role or permission selection.');
            }
            $locked->syncRoles($roleModels);
            $locked->syncPermissions($permissionModels);
            $after = $this->snapshot($locked);
            if ($before !== $after) {
                DB::table('authorization_change_logs')->insert(['actor_id'=>$actorId,'user_id'=>$locked->id,'before'=>json_encode($before, JSON_THROW_ON_ERROR),'after'=>json_encode($after, JSON_THROW_ON_ERROR),'created_at'=>now(),'reason'=>$reason]);
            }
        });
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function snapshot(User $user): array
    {
        return ['roles'=>$user->roles()->orderBy('name')->pluck('name')->all(), 'permissions'=>$user->permissions()->orderBy('name')->pluck('name')->all()];
    }
}
