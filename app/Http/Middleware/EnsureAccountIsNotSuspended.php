<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

class EnsureAccountIsNotSuspended
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::guard('sanctum')->user();

        if ($user && $user->suspended_at) {
            return response()->json([
                'message' => 'This account has been suspended. Contact support for assistance.',
            ], 403);
        }

        return $next($request);
    }
}
