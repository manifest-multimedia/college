<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/** Preserve Laravel's normal provider for all non-roster identities. */
final class AuthCentralStaffUserProvider extends EloquentUserProvider
{
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        $staff = app(AuthCentralStaffAccess::class);
        if ($user instanceof User && $staff->manages($user)) {
            $password = $credentials['password'] ?? null;

            return is_string($password) && $staff->validatePassword($user, $password);
        }

        return parent::validateCredentials($user, $credentials);
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        if ($user instanceof User && app(AuthCentralStaffAccess::class)->manages($user)) {
            return;
        }

        parent::rehashPasswordIfRequired($user, $credentials, $force);
    }
}
