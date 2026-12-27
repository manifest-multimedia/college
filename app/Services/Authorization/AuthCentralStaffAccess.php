<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Restore an institution-approved legacy staff roster. The roster is an
 * explicit local ID:provider ID mapping, never a runtime email lookup.
 */
final class AuthCentralStaffAccess
{
    public function __construct(private AuthCentralIdentity $identity) {}

    /** @return array<int,int> */
    private function roster(): array
    {
        if (config('authentication.method') !== 'authcentral') {
            return [];
        }

        $configured = config('authentication.authcentral.legacy_staff_roster');
        if (! is_string($configured) || trim($configured) === '') {
            return [];
        }

        $roster = [];
        foreach (explode(',', $configured) as $pair) {
            if (! preg_match('/\A([1-9][0-9]*):([1-9][0-9]*)\z/D', trim($pair), $matches)) {
                throw new \DomainException('Invalid AuthCentral staff roster.');
            }
            $local = $this->identity->identifier($matches[1]);
            $remote = $this->identity->identifier($matches[2]);
            if (isset($roster[$local]) || in_array($remote, $roster, true)) {
                throw new \DomainException('Conflicting AuthCentral staff roster.');
            }
            $roster[$local] = $remote;
        }

        return $roster;
    }

    /** Called only following the state-bound, email-verified provider callback. */
    public function restore(array $remote, ?int $signedInLocalId = null): ?User
    {
        if (config('authentication.authcentral.sso_signin_enabled') !== true
            || ($remote['status'] ?? null) !== 'active'
            || empty($remote['email_verified_at']) || ! is_string($remote['email'] ?? null)) {
            return null;
        }

        $externalId = $this->identity->identifier($remote['id'] ?? null);
        $localId = array_search($externalId, $this->roster(), true);
        if ($localId === false || ($signedInLocalId !== null && $signedInLocalId !== $localId)) {
            return null;
        }

        return DB::transaction(function () use ($localId, $externalId, $remote) {
            $user = User::query()->lockForUpdate()->find($localId);
            if (! $user || ! $this->identity->emailMatches($user->email, $remote['email'])
                || ($user->authcentral_user_id === null && $user->authcentral_issuer !== null)
                || ! $user->roles()->where('name', '!=', 'Student')->exists()) {
                return null;
            }

            return $this->identity->bindVerified($localId, $externalId, 'institution-approved-staff-roster');
        }, 3);
    }

    /** Only the approved, bound accounts use provider-authoritative regular login. */
    public function manages(User $user): bool
    {
        if ($user->authcentral_user_id === null || config('authentication.method') !== 'authcentral') {
            return false;
        }

        // A malformed configured roster must fail closed, rather than allow
        // an old mirrored local password to authenticate.
        try {
            return $user->authcentral_issuer === $this->identity->issuer()
                && ($this->roster()[$user->id] ?? null) === (int) $user->authcentral_user_id;
        } catch (\DomainException) {
            return filled(config('authentication.authcentral.legacy_staff_roster'));
        }
    }

    /**
     * Refresh the local hash after successful SSO, not from the browser or a
     * token response. AuthCentral remains authoritative for future logins.
     */
    public function synchronize(User $user): void
    {
        if ($this->manages($user)) {
            $this->withRemoteCredential($user, null);
        }
    }

    public function validatePassword(User $user, #[\SensitiveParameter] string $password): bool
    {
        return $this->withRemoteCredential($user, $password);
    }

    private function passwordSyncEnabled(): bool
    {
        if (config('authentication.password_sync.enabled') !== true) {
            return false;
        }

        $stored = DB::table('settings')->where('key', 'password_sync_enabled')->value('value');

        return $stored === null || filter_var($stored, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    private function withRemoteCredential(User $user, #[\SensitiveParameter] ?string $password): bool
    {
        try {
            return DB::transaction(function () use ($user, $password) {
                $local = User::query()->lockForUpdate()->find($user->id);
                if (! $local || $local->authcentral_issuer !== $this->identity->issuer()
                    || ($this->roster()[$local->id] ?? null) !== (int) $local->authcentral_user_id) {
                    return false;
                }
                $provider = DB::connection('authcentral');

                return $provider->transaction(function () use ($provider, $local, $user, $password) {
                    $account = $provider->table('users')->where('id', $local->authcentral_user_id)
                        ->lockForUpdate()->first(['email', 'status', 'email_verified_at', 'password',
                            'two_factor_confirmed_at']);
                    if (! $account || $account->status !== 'active' || ! $account->email_verified_at
                        || ! $this->identity->emailMatches($local->email, $account->email)
                        // AuthCentral Fortify requires confirmed enrollment; pending setup
                        // does not activate MFA (same policy as its credential API).
                        || filled($account->two_factor_confirmed_at)
                        || ! is_string($account->password) || ! Hash::isHashed($account->password)) {
                        return false;
                    }

                    if ($password !== null && ! Hash::check($password, $account->password)) {
                        return false;
                    }
                    // Copy only the provider's compatible password hash inside
                    // the existing private DB connection; never expose it.
                    if ($this->passwordSyncEnabled() && ! hash_equals($local->password, $account->password)) {
                        $local->forceFill(['password' => $account->password])->save();
                    }
                    $user->setRawAttributes($local->getAttributes(), true);

                    return true;
                });
            });
        } catch (\Throwable $exception) {
            // Exception messages/SQL bindings can contain credential material.
            Log::warning('AuthCentral staff credential check unavailable.', [
                'user_id' => $user->id, 'exception' => get_class($exception),
            ]);

            return false;
        }
    }
}
