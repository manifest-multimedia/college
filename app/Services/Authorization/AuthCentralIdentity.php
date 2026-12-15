<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AuthCentralIdentity
{
    /**
     * Internal primitive only: callers must independently verify identity ownership.
     * Never invoke from an email-only match or an untrusted request.
     */
    public function bindVerified(int $localId, int $externalId): User
    {
        if ($localId < 1 || $externalId < 1) {
            throw new \DomainException('Invalid identity identifier.');
        }

        return DB::transaction(function () use ($localId, $externalId) {
            $user = User::query()->lockForUpdate()->findOrFail($localId);
            if ($user->authcentral_user_id !== null && (int) $user->authcentral_user_id !== $externalId) {
                throw new \DomainException('Local identity is already bound.');
            }
            if (User::query()->where('authcentral_user_id', $externalId)->whereKeyNot($localId)->exists()) {
                throw new \DomainException('External identity is already bound.');
            }
            $user->authcentral_user_id = $externalId;
            $user->save();

            return $user;
        }, 3);
    }

    public function resolve(int $externalId): ?User
    {
        if ($externalId < 1) {
            throw new \DomainException('Invalid identity identifier.');
        }

        return User::query()->where('authcentral_user_id', $externalId)->first();
    }
}
