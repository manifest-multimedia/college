<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuthorizationAuditController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless($request->user()?->hasAnyRole(['System', 'Super Admin']), 403);
        $filters = $request->validate([
            'type' => 'nullable|in:user,role,permission',
            'actor' => 'nullable|integer|min:1',
            'target' => 'nullable|integer|min:1',
        ]);
        $users = DB::table('authorization_change_logs as l')->leftJoin('users as a', 'a.id', '=', 'l.actor_id')->leftJoin('users as t', 't.id', '=', 'l.user_id')
            ->selectRaw("l.id, 'user' as type, l.user_id as target_id, t.name as target_name, l.actor_id, a.name as actor_name, l.before, l.after, l.reason, l.created_at");
        $roles = DB::table('role_permission_change_logs as l')->leftJoin('users as a', 'a.id', '=', 'l.actor_id')->leftJoin('roles as t', 't.id', '=', 'l.role_id')
            ->selectRaw("l.id, 'role' as type, l.role_id as target_id, t.name as target_name, l.actor_id, a.name as actor_name, l.before, l.after, NULL as reason, l.created_at");
        $permissions = DB::table('permission_definition_change_logs as l')->leftJoin('users as a', 'a.id', '=', 'l.actor_id')->leftJoin('permissions as t', 't.id', '=', 'l.permission_id')
            ->selectRaw("l.id, 'permission' as type, l.permission_id as target_id, t.name as target_name, l.actor_id, a.name as actor_name, l.before, l.after, NULL as reason, l.created_at");
        $query = DB::query()->fromSub($users->unionAll($roles)->unionAll($permissions), 'audit');
        foreach (['type'=>'type', 'actor'=>'actor_id', 'target'=>'target_id'] as $filter => $column) {
            if (!empty($filters[$filter])) $query->where($column, $filters[$filter]);
        }
        $events = $query->orderByDesc('created_at')->orderBy('type')->orderByDesc('id')->paginate(25)->withQueryString();
        return response()->view('settings.authorization-audit', compact('events', 'filters'))->header('Cache-Control', 'private, no-store');
    }
}
