<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMarketplaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isAdmin()) {
            if ($request->expectsJson()) {
                abort(403, 'Administrator accounts use the admin dashboard.');
            }

            return redirect()->route('admin.dashboard');
        }

        return $next($request);
    }
}
