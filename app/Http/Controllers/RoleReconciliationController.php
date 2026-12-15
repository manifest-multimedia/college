<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use App\Services\Authorization\UserAccess;

final class RoleReconciliationController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $filters = $request->validate(['category'=>'nullable|in:student,other']);
        $base = User::query()->whereDoesntHave('roles');
        $studentCount = (clone $base)->whereHas('linkedStudents')->count();
        $otherCount = (clone $base)->whereDoesntHave('linkedStudents')->count();
        $query = $base->with(['linkedStudents', 'permissions']);
        if (($filters['category'] ?? '') === 'student') $query->whereHas('linkedStudents');
        if (($filters['category'] ?? '') === 'other') $query->whereDoesntHave('linkedStudents');
        $users = $query->orderBy('id')->paginate(25)->withQueryString();
        return response()->view('settings.role-reconciliation', compact('users','studentCount','otherCount','filters'))->header('Cache-Control','private, no-store');
    }
    public function recover(Request $request, int $user)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $data = $request->validate(['confirm'=>'accepted','reason'=>'required|string|min:10|max:1000']);
        DB::transaction(function () use ($request, $user, $data) {
            $account = User::query()->lockForUpdate()->findOrFail($user);
            $students = $account->linkedStudents()->lockForUpdate()->get();
            abort_unless($students->count() === 1 && strtolower(trim($students->first()->status)) === 'active', 409, 'Account must have exactly one active linked student.');
            abort_if($account->roles()->exists(), 409, 'Account already has a role.');
            // Do not restore access that was explicitly revoked in recorded history.
            abort_if(DB::table('authorization_change_logs')->where('user_id',$user)->exists(), 409, 'Recorded access history requires individual review.');
            $role = Role::where('name','Student')->where('guard_name','web')->firstOrFail();
            app(UserAccess::class)->update($account, [$role->id], $account->permissions()->pluck('permissions.id')->all(), $request->user()->id, $data['reason']);
        });
        return redirect()->route('settings.role-reconciliation')->with('success','Student role restored locally. Review AuthCentral synchronization separately.');
    }
}
