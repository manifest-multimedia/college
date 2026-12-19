<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RoleRecovery
{
    /** Call inside a transaction; accounts are locked in ascending ID order. */
    public function snapshot(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids, SORT_NUMERIC);
        if ($ids === [] || count($ids) !== count(array_unique($ids))) {
            throw new HttpException(409, 'Select distinct accounts for review.');
        }

        $rows = [];
        foreach ($ids as $id) {
            $account = User::query()->lockForUpdate()->findOrFail($id);
            $students = $account->linkedStudents()->lockForUpdate()->get();
            if ($students->count() !== 1 || ! $students->first()->isActive()) {
                throw new HttpException(409, 'Selected account is not an eligible active student.');
            }
            $student = $students->first();
            if (!is_string($student->email) || !filter_var($student->email,FILTER_VALIDATE_EMAIL)
                || !app(AuthCentralIdentity::class)->emailMatches($account->email,$student->email)) {
                throw new HttpException(409,'Student linkage is missing a matching account email; manual review required.');
            }
            // Locking reads avoid stale MySQL REPEATABLE READ snapshots after
            // another request was waiting for the same account lock.
            if (DB::table('model_has_roles')->where('model_id', $id)
                    ->where('model_type', User::class)->lockForUpdate()->exists()
                || DB::table('authorization_change_logs')->where('user_id', $id)->lockForUpdate()->exists()) {
                throw new HttpException(409, 'Selected account requires individual review.');
            }

            $rows[] = [
                'id' => $account->id,
                'name' => $account->name,
                'email' => $account->email,
                'student' => $students->first()->student_id,
                'student_record' => $students->first()->id,
                'student_email' => $student->email,
                'student_status' => $student->status,
                'permissions' => $account->permissions()->orderBy('permissions.id')->lockForUpdate()->pluck('permissions.id')->all(),
            ];
        }
        return $rows;
    }

    /** Entire batch is committed or rolled back together. */
    public function restore(array $ids, int $actorId, string $reason, ?array $preview = null): int
    {
        return DB::transaction(function () use ($ids, $actorId, $reason, $preview) {
            $actor = User::query()->lockForUpdate()->find($actorId);
            if (!$actor || !$actor->roles()->where('name','System')->where('guard_name','web')->lockForUpdate()->exists()) throw new HttpException(403,'System authority is required.');
            $rows = $this->snapshot($ids);
            if ($preview !== null && $rows !== $preview) {
                throw new HttpException(409, 'Account details changed. Preview again.');
            }

            $role = Role::where('name', 'Student')->where('guard_name', 'web')->firstOrFail();
            foreach ($rows as $row) {
                app(UserAccess::class)->update(
                    User::findOrFail($row['id']), [$role->id], $row['permissions'], $actorId, $reason
                );
            }
            return count($rows);
        }, 3);
    }
}
