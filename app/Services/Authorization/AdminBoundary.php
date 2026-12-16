<?php

namespace App\Services\Authorization;

use App\Models\User;
use Spatie\Permission\Models\Role;

final class AdminBoundary
{
    private const RANKS = ['administrator' => 1, 'admin' => 1, 'super admin' => 2, 'system' => 3];

    private function rank(iterable $names): int
    {
        $rank = 0;
        foreach ($names as $name) {
            $rank = max($rank, self::RANKS[strtolower(trim((string)$name))] ?? 0);
        }
        return $rank;
    }

    public function assertUser(User $actor, User $target, array $roles = [], array $permissions = []): void
    {
        $rank = $this->rank($actor->getRoleNames());
        if ($rank === 3) return;
        $selected = Role::where('guard_name', 'web')->whereIn('id', $roles)->get();
        if ($rank === 0 || $this->rank($target->getRoleNames()) >= $rank
            || $this->rank($selected->pluck('name')) >= $rank) {
            throw new \DomainException('Administrative hierarchy prohibits this change.');
        }
        $allowed = $actor->getAllPermissions()->pluck('id');
        $requested = $selected->flatMap(fn ($role) => $role->permissions->pluck('id'))->merge($permissions);
        if ($requested->diff($allowed)->isNotEmpty() || $target->getAllPermissions()->pluck('id')->diff($allowed)->isNotEmpty()) {
            throw new \DomainException('Access exceeds your delegated permissions.');
        }
    }

    public function assertRole(User $actor, ?Role $role, string $name, array $permissions): void
    {
        $rank = $this->rank($actor->getRoleNames());
        if ($rank === 3) return;
        $allowed = $actor->getAllPermissions()->pluck('id');
        if ($rank === 0 || $this->rank([$name, $role?->name]) >= $rank
            || collect($permissions)->diff($allowed)->isNotEmpty()
            || ($role && $role->permissions->pluck('id')->diff($allowed)->isNotEmpty())) {
            throw new \DomainException('Role exceeds your delegated authority.');
        }
    }
}
