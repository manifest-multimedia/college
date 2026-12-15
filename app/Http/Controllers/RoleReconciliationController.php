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
    private function batchSnapshot(array $ids): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $account = User::query()->lockForUpdate()->findOrFail($id);
            $students = $account->linkedStudents()->lockForUpdate()->get();
            abort_unless($students->count() === 1 && strtolower(trim($students->first()->status)) === 'active', 409, 'Selected account is not an eligible active student.');
            abort_if($account->roles()->exists() || DB::table('authorization_change_logs')->where('user_id',$id)->exists(), 409, 'Selected account requires individual review.');
            $rows[] = ['id'=>$account->id,'name'=>$account->name,'email'=>$account->email,'student'=>$students->first()->student_id,'student_record'=>$students->first()->id,'permissions'=>$account->permissions()->orderBy('permissions.id')->pluck('permissions.id')->all()];
        }
        return $rows;
    }

    public function preview(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $data = $request->validate(['users'=>'required|array|min:1|max:25','users.*'=>'required|integer|distinct|min:1']);
        $ids = array_map('intval',$data['users']); sort($ids);
        $rows = DB::transaction(fn () => $this->batchSnapshot($ids));
        $token = \Illuminate\Support\Str::random(48);
        $request->session()->put('role_recovery_preview', ['token'=>$token,'actor'=>$request->user()->id,'expires'=>now()->addMinutes(10)->timestamp,'rows'=>$rows]);
        return response()->view('settings.role-recovery-preview', compact('rows','token'))->header('Cache-Control','private, no-store');
    }

    public function approve(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $data = $request->validate(['token'=>'required|string','confirm'=>'accepted','reason'=>'required|string|min:10|max:1000']);
        $preview = $request->session()->get('role_recovery_preview');
        abort_unless($preview && $preview['actor'] === $request->user()->id && $preview['expires'] >= now()->timestamp && hash_equals($preview['token'],$data['token']),409,'Preview expired or invalid.');
        DB::transaction(function () use ($preview,$request,$data) {
            $rows = $this->batchSnapshot(array_column($preview['rows'],'id'));
            abort_unless($rows === $preview['rows'],409,'Account details changed. Preview again.');
            $role = Role::where('name','Student')->where('guard_name','web')->firstOrFail();
            foreach ($rows as $row) app(UserAccess::class)->update(User::findOrFail($row['id']),[$role->id],$row['permissions'],$request->user()->id,$data['reason']);
        });
        $request->session()->forget('role_recovery_preview');
        return redirect()->route('settings.role-reconciliation')->with('success',count($preview['rows']).' Student roles restored locally. Review AuthCentral synchronization separately.');
    }
}
