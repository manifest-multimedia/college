<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AuthCentralIdentity
{
    public function issuer(): string
    {
        $issuer = config('authentication.authcentral.identity_namespace');
        if (! is_string($issuer) || ! preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/D', $issuer)) {
            throw new \DomainException('AuthCentral identity namespace is not configured.');
        }

        return $issuer;
    }

    public function identifier(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^[1-9][0-9]*$/D', (string) $value)
            || (string) (int) $value !== (string) $value) {
            throw new \DomainException('Invalid AuthCentral identity identifier.');
        }
        return (int) $value;
    }

    public function emailMatches(string $first, string $second): bool
    {
        return strcasecmp(trim($first), trim($second)) === 0;
    }

    /**
     * Call only after independently proving ownership of both accounts.
     * An email match alone is never evidence of ownership.
     */
    public function bindVerified(int $localId, int $externalId, string $method = 'verified-review', ?int $actorId = null): User
    {
        $this->identifier($localId);
        $this->identifier($externalId);
        $issuer = $this->issuer();

        return DB::transaction(function () use ($localId, $externalId, $issuer, $method, $actorId) {
            $user = User::query()->lockForUpdate()->findOrFail($localId);
            if ($user->authcentral_user_id !== null) {
                if ((int) $user->authcentral_user_id !== $externalId || $user->authcentral_issuer !== $issuer) {
                    throw new \DomainException('Local identity is already bound or requires review.');
                }
                return $user;
            }
            if (User::query()->where('authcentral_user_id', $externalId)->whereKeyNot($localId)->exists()) {
                throw new \DomainException('External identity is already bound.');
            }
            $user->authcentral_user_id = $externalId;
            $user->authcentral_issuer = $issuer;
            $user->save();
            DB::table('authcentral_identity_binding_logs')->insert([
                'user_id'=>$localId, 'external_id'=>$externalId, 'issuer'=>$issuer,
                'method'=>$method, 'actor_id'=>$actorId, 'created_at'=>now(),
            ]);

            return $user;
        }, 3);
    }

    public function resolve(int $externalId): ?User
    {
        return User::query()->where('authcentral_user_id', $this->identifier($externalId))
            ->where('authcentral_issuer', $this->issuer())->first();
    }

    /** Resolve both stable ID and current email without linking or changing either account. */
    public function resolveVerified(int $externalId, string $email): ?User
    {
        $user = $this->resolve($externalId);
        return $user && $this->emailMatches($user->email, $email) ? $user : null;
    }
}
