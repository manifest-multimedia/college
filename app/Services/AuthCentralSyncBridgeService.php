<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthCentralSyncBridgeService
{
    protected ?bool $isAvailable = null;

    /**
     * Check if AuthCentral database connection is configured and reachable.
     */
    public function isAvailable(): bool
    {
        if ($this->isAvailable !== null) {
            return $this->isAvailable;
        }

        $authMethod = config('authentication.method', 'authcentral');
        if ($authMethod !== 'authcentral') {
            return $this->isAvailable = false;
        }

        $databaseName = config('database.connections.authcentral.database');
        if (blank($databaseName)) {
            return $this->isAvailable = false;
        }

        try {
            DB::connection('authcentral')->getPdo();
            return $this->isAvailable = true;
        } catch (\Throwable $e) {
            Log::warning('AuthCentral database connection is not available.', ['exception'=>get_class($e)]);
            return $this->isAvailable = false;
        }
    }

    private function passwordSyncEnabled(): bool
    {
        if (config('authentication.method') !== 'authcentral'
            || config('authentication.password_sync.enabled') !== true) {
            return false;
        }
        $stored = DB::table('settings')->where('key', 'password_sync_enabled')->value('value');
        return $stored === null || filter_var($stored, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * Synchronize credentials only for an explicitly bound local account.
     * Existing remote accounts are never selected by email, and this method
     * never provisions remote identities or changes any role assignments.
     */
    public function syncCollegeUser(User $user, string $plainPassword, ?string $roleName = null): array
    {
        if (! $this->passwordSyncEnabled()) {
            return ['success'=>false, 'action'=>'disabled', 'message'=>'Password synchronization is disabled.'];
        }
        if (! $this->isAvailable()) {
            return ['success'=>false, 'action'=>'skipped', 'message'=>'AuthCentral is unavailable.'];
        }
        // The two connections cannot share a transaction. Never send an
        // uncommitted password (or one superseded by a newer local reset).
        if (DB::connection()->transactionLevel() > 0) {
            return ['success'=>false, 'action'=>'skipped', 'message'=>'Commit the local credential change before synchronizing.'];
        }

        try {
            $identity = app(\App\Services\Authorization\AuthCentralIdentity::class);
            return DB::transaction(function () use ($user, $plainPassword, $identity) {
                $local = User::query()->lockForUpdate()->findOrFail($user->id);
                if ($local->authcentral_issuer !== $identity->issuer() || ! $local->authcentral_user_id) {
                    return ['success'=>false, 'action'=>'review_required', 'message'=>'Account identity must be verified before credential synchronization.'];
                }
                if (! Hash::check($plainPassword, $local->password)) {
                    return ['success'=>false, 'action'=>'stale', 'message'=>'Local credential has changed; synchronization skipped.'];
                }
                $externalId = $identity->identifier($local->authcentral_user_id);
                $remote = DB::connection('authcentral');
                return $remote->transaction(function () use ($remote, $identity, $externalId, $local, $plainPassword) {
                    $account = $remote->table('users')->where('id', $externalId)->lockForUpdate()->first();
                    if (! $account || ! $identity->emailMatches($local->email, $account->email) || $account->status !== 'active') {
                        return ['success'=>false, 'action'=>'review_required', 'message'=>'Remote identity does not match an active bound account.'];
                    }
                    $remote->table('users')->where('id', $externalId)->update([
                        'password'=>Hash::make($plainPassword), 'updated_at'=>now(),
                    ]);
                    return ['success'=>true, 'action'=>'updated', 'authcentral_user_id'=>$externalId];
                });
            });
        } catch (\Throwable $e) {
            // SQL exceptions can contain credential hashes and other sensitive values.
            Log::warning('AuthCentral credential synchronization failed', ['user_id'=>$user->id, 'exception'=>get_class($e)]);
            return ['success'=>false, 'action'=>'error', 'message'=>'Credential synchronization failed.'];
        }
    }

    /** Reject stale webhooks and unbound or inactive identities. */
    public function acceptCurrentRemotePassword(int $externalId, string $email, string $password): bool
    {
        if (! $this->passwordSyncEnabled() || ! $this->isAvailable()) {
            return false;
        }
        try {
            $identity = app(\App\Services\Authorization\AuthCentralIdentity::class);
            return DB::transaction(function () use ($identity, $externalId, $email, $password) {
                $local = User::query()->where('authcentral_user_id', $identity->identifier($externalId))
                    ->where('authcentral_issuer', $identity->issuer())->lockForUpdate()->first();
                if (! $local || ! $identity->emailMatches($local->email, $email)) {
                    return false;
                }
                $remote = DB::connection('authcentral');
                return $remote->transaction(function () use ($remote, $local, $externalId, $password, $identity) {
                    $account = $remote->table('users')->where('id', $externalId)->lockForUpdate()->first();
                    if (! $account || $account->status !== 'active' || ! $identity->emailMatches($local->email, $account->email)
                        || ! is_string($account->password) || ! Hash::check($password, $account->password)) {
                        return false;
                    }
                    if (! Hash::check($password, $local->password)) {
                        $local->password = Hash::make($password);
                        return $local->save();
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            Log::warning('AuthCentral inbound credential synchronization failed.', ['exception'=>get_class($e)]);
            return false;
        }
    }

    public function syncStudent(Student $student, string $plainPassword): array
    {
        $student = $student->fresh();
        $user = $student?->user_id ? User::find($student->user_id) : null;
        if (! $user || ! is_string($student->email) || strcasecmp(trim($student->email), trim($user->email)) !== 0) {
            return ['success'=>false, 'action'=>'review_required', 'message'=>'Student is not explicitly linked to a matching College account.'];
        }
        return $this->syncCollegeUser($user, $plainPassword);
    }

    /**
     * Retained as a fail-closed compatibility boundary. AuthCentral's
     * model_has_roles table is global, not an institution/application registry.
     */
    public function syncRoleAssignments(User $user): array
    {
        return ['success'=>false, 'action'=>'disabled', 'message'=>'College360 roles are local; AuthCentral global assignments are not synchronized.'];
    }

    /**
     * Read-only legacy email inventory. A match is not proof of identity.
     */
    public function syncMissingStudents(
        ?int $limit = null,
        bool $dryRun = false,
        ?callable $progressCallback = null
    ): array {
        if (! $dryRun) {
            return ['success'=>false, 'message'=>'Bulk remote provisioning is disabled pending verified identity reconciliation.', 'total_checked'=>0, 'missing_count'=>0, 'synced_count'=>0];
        }
        if (! $this->isAvailable()) {
            return [
                'success' => false,
                'message' => 'AuthCentral database connection is not available.',
                'total_checked' => 0,
                'missing_count' => 0,
                'synced_count' => 0,
            ];
        }

        $authCentralEmails = DB::connection('authcentral')
            ->table('users')
            ->pluck('email')
            ->map(fn ($e) => strtolower(trim($e)))
            ->flip()
            ->all();

        $query = Student::whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('id');

        if ($limit) {
            $query->limit($limit);
        }

        $students = $query->get();
        $totalChecked = $students->count();
        $missingCount = 0;
        $syncedCount = 0;
        $failedCount = 0;

        foreach ($students as $student) {
            $email = strtolower(trim($student->email));
            if (! isset($authCentralEmails[$email])) {
                $missingCount++;
            }

            if ($progressCallback) {
                $progressCallback($student, $missingCount, $syncedCount);
            }
        }

        return [
            'success' => true,
            'dry_run' => $dryRun,
            'total_checked' => $totalChecked,
            'missing_count' => $missingCount,
            'synced_count' => $syncedCount,
            'failed_count' => $failedCount,
        ];
    }
}
