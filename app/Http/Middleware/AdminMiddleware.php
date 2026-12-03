<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && (int) $user->role_id === 1) {
            if (!$user->is_active) {
                Log::notice('security.access_denied', [
                    'user_id' => $user->getAuthIdentifier(),
                    'role' => 'admin',
                    'reason' => 'inactive_account',
                    'route' => $request->route()?->getName(),
                ]);

                auth()->guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    abort(403);
                }

                return redirect()->route('login');
            }

            return $next($request);
        }
        
        // If logged in but wrong role, redirect to appropriate dashboard
        if (auth()->check()) {
            $roleId = (int) auth()->user()->role_id;
            return match ($roleId) {
                2 => redirect()->route('teamadmin.dashboard'),
                3 => redirect()->route('user.dashboard'),
                default => redirect()->route('login'),
            };
        }
        
        return redirect()->route('login')->with('error', 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้');
    }
}
