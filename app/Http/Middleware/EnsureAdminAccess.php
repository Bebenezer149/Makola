<?php

namespace App\Http\Middleware;

use App\Models\AdminAccount;
use Closure;
use Illuminate\Http\Request;

class EnsureAdminAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $account = $user
            ? AdminAccount::where('user_id', $user->id)->where('is_active', true)->first()
            : null;

        if (! $account || $user->suspended_at) {
            return response()->json(['message' => 'Administrator access is unavailable.'], 403);
        }

        $accessToken = $user->currentAccessToken();
        if (! $accessToken
            || $accessToken->name !== 'admin-dashboard'
            || ! \in_array('admin', $accessToken->abilities, true)) {
            return response()->json(['message' => 'Administrator sign-in with OTP is required.'], 403);
        }

        $request->attributes->set('adminAccount', $account);

        return $next($request);
    }
}
