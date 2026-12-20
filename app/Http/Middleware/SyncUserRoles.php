<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SyncUserRoles
{
    public function handle(Request $request, Closure $next): Response
    {
        // Authentication never grants or restores authorization.
        return $next($request);
    }
}
