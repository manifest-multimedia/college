<?php

namespace App\Http\Middleware;

use App\Services\Email\EmailManagementSettings;
use Closure;
use Illuminate\Http\Request;

class EnsureEmailManagementEnabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(app(EmailManagementSettings::class)->enabled(), 404);

        return $next($request);
    }
}
