<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Authorization\RoleRecovery;

final class RoleReconciliationController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $filters = $request->validate(['category'=>'nullable|in:student,other']);
        $base = User::query()->whereDoesntHave('roles');
        $studentCount = (clone $base)->whereHas('linkedStudents')->count();
        $otherCount = (clone $base)->whereDoesntHave('linkedStudents')->count();
        $query = $base->with(['linkedStudents', 'permissions','roles']);
        if (($filters['category'] ?? '') === 'student') $query->whereHas('linkedStudents');
        if (($filters['category'] ?? '') === 'other') $query->whereDoesntHave('linkedStudents');
        $users = $query->orderBy('id')->paginate(25)->withQueryString();
        $states = app(\App\Services\Authorization\InstitutionalReconciliation::class)->rows($users->getCollection())->keyBy(fn ($row)=>$row['user']->id);
        $labels = \App\Services\Authorization\InstitutionalReconciliation::ROLE_LABELS;
        return response()->view('settings.role-reconciliation', compact('users','studentCount','otherCount','filters','states','labels'))->header('Cache-Control','private, no-store');
    }
    public function recover(Request $request, int $user)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        // Legacy direct mutation endpoint is intentionally fail-closed.
        abort(409,'Preview the account and approve the reviewed recovery instead.');
    }
    public function preview(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $data = $request->validate(['users'=>'required|array|min:1|max:25','users.*'=>'required|integer|distinct|min:1']);
        $ids = array_map('intval',$data['users']); sort($ids);
        $rows = DB::transaction(fn () => app(RoleRecovery::class)->snapshot($ids));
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
        app(RoleRecovery::class)->restore(
            array_column($preview['rows'], 'id'), $request->user()->id, $data['reason'], $preview['rows']
        );
        $request->session()->forget('role_recovery_preview');
        return redirect()->route('settings.role-reconciliation')->with('success',count($preview['rows']).' Student roles restored locally. Review AuthCentral synchronization separately.');
    }
}
