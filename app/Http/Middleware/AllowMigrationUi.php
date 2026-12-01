<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AllowMigrationUi
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(
            app()->environment(['local', 'testing'])
            && config('security.migration_ui') === true
            && $request->user()?->is_active,
            404
        );

        return $next($request);
    }
}
