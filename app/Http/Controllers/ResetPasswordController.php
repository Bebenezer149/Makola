<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ResetPasswordController extends Controller
{
    //

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'phone_number' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $reset = DB::transaction(function () use ($validated) {
            $user = User::whereIn(
                'phone_number',
                PhoneNumber::lookupVariants($validated['phone_number']),
            )->lockForUpdate()->first();

            if (! $user) {
                return false;
            }

            $resetToken = DB::table('phone_password_reset_tokens')
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            if (! $resetToken) {
                return false;
            }

            if (Carbon::parse($resetToken->created_at)->addHour()->isPast()) {
                DB::table('phone_password_reset_tokens')->where('user_id', $user->id)->delete();

                return false;
            }

            if (! Hash::check($validated['token'], $resetToken->token_hash)) {
                return false;
            }

            $user->forceFill([
                'password' => Hash::make($validated['password']),
                'remember_token' => Str::random(60),
            ])->save();
            DB::table('phone_password_reset_tokens')->where('user_id', $user->id)->delete();
            event(new PasswordReset($user));

            return true;
        });

        if (! $reset) {
            return response()->json([
                'success' => false,
                'message' => 'This password reset link is invalid or has expired. Request a new link.',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Your password has been reset successfully.',
        ]);
    }
}
