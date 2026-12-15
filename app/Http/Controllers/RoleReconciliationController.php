<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

final class RoleReconciliationController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless($request->user()?->hasRole('System'), 403);
        $filters = $request->validate(['category'=>'nullable|in:student,other']);
        $base = User::query()->whereDoesntHave('roles');
        $studentCount = (clone $base)->whereHas('student')->count();
        $otherCount = (clone $base)->whereDoesntHave('student')->count();
        $query = $base->with(['student', 'permissions']);
        if (($filters['category'] ?? '') === 'student') $query->whereHas('student');
        if (($filters['category'] ?? '') === 'other') $query->whereDoesntHave('student');
        $users = $query->orderBy('id')->paginate(25)->withQueryString();
        return response()->view('settings.role-reconciliation', compact('users','studentCount','otherCount','filters'))->header('Cache-Control','private, no-store');
    }
}
