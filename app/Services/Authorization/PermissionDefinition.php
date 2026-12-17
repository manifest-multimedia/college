<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/** A definition is shared by every role and directly authorized account. */
final class PermissionDefinition
{
    public function fingerprint(Permission $permission): string
    {
        return hash('sha256', json_encode($this->snapshot($permission), JSON_THROW_ON_ERROR));
    }

    private function snapshot(Permission $permission): array
    {
        return ['name'=>$permission->name, 'guard'=>$permission->guard_name, 'description'=>$permission->description];
    }

    private function requireSystem(User $actor): void
    {
        abort_unless($actor->fresh()?->hasRole('System'), 403);
    }

    private function isAssigned(Permission $permission): bool
    {
        // Use locking reads against both Spatie pivots. A direct assignment
        // is just as important as a role assignment and must not cascade away.
        return DB::table('role_has_permissions')->where('permission_id',$permission->id)->lockForUpdate()->exists()
            || DB::table('model_has_permissions')->where('permission_id',$permission->id)->lockForUpdate()->exists();
    }

    private function audit(User $actor, Permission $permission, array $before, array $after): void
    {
        if ($before === $after) return;
        DB::table('permission_definition_change_logs')->insert([
            'actor_id'=>$actor->id,'permission_id'=>$permission->id,
            'before'=>json_encode($before,JSON_THROW_ON_ERROR),'after'=>json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>now(),
        ]);
    }

    public function save(User $actor, ?int $id, array $data, ?string $expected): Permission
    {
        $this->requireSystem($actor);
        return DB::transaction(function () use ($actor,$id,$data,$expected) {
            $permission = $id ? Permission::query()->lockForUpdate()->findOrFail($id) : new Permission;
            $before = $id ? $this->snapshot($permission) : [];
            if ($id && $expected !== $this->fingerprint($permission)) throw new StaleAccessEdit;
            if ($id && $permission->name === 'canteen.access' && ($data['name'] !== 'canteen.access' || $data['guard_name'] !== 'web')) {
                throw new \DomainException('The canteen access permission definition is reserved.');
            }
            if ($id && ($permission->name !== $data['name'] || $permission->guard_name !== $data['guard_name']) && $this->isAssigned($permission)) {
                throw new \DomainException('Assigned permissions cannot be renamed or moved to another guard.');
            }
            $permission->fill($data)->save();
            $this->audit($actor,$permission,$before,$this->snapshot($permission));
            return $permission;
        },3);
    }

    public function delete(User $actor, int $id, ?string $expected): void
    {
        $this->requireSystem($actor);
        DB::transaction(function () use ($actor,$id,$expected) {
            $permission = Permission::query()->lockForUpdate()->findOrFail($id);
            if ($expected !== $this->fingerprint($permission)) throw new StaleAccessEdit;
            if ($permission->name === 'canteen.access') throw new \DomainException('The canteen access permission definition is reserved.');
            if ($this->isAssigned($permission)) throw new \DomainException('Permission cannot be deleted while assigned to a role or user.');
            $this->audit($actor,$permission,$this->snapshot($permission),[]);
            $permission->delete();
        },3);
    }
}
