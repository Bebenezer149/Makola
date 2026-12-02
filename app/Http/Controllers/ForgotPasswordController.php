<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MoolreService;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ForgotPasswordController extends Controller
{
    public function sendResetLink(Request $request)
    {
        $request->validate([
            'phone_number' => ['required', 'string', 'max:32'],
        ]);

        $user = User::whereIn('phone_number', PhoneNumber::lookupVariants($request->input('phone_number')))->first();
        $message = 'If an account exists for this phone, a reset link has been sent.';

        if (! $user) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        $token = Str::random(64);
        $tokenHash = Hash::make($token);
        $tokenCreated = DB::transaction(function () use ($user, $tokenHash) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser) {
                return false;
            }

            $existing = DB::table('phone_password_reset_tokens')
                ->where('user_id', $lockedUser->id)
                ->lockForUpdate()
                ->first();
            if ($existing && Carbon::parse($existing->created_at)->gt(now()->subMinute())) {
                return false;
            }

            DB::table('phone_password_reset_tokens')->updateOrInsert(
                ['user_id' => $lockedUser->id],
                ['token_hash' => $tokenHash, 'created_at' => now()],
            );

            return true;
        });

        if (! $tokenCreated) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        try {
            $resetUrl = rtrim((string) config('app.frontend_url'), '/').'/reset-password?token='
                .rawurlencode($token).'&phone='.rawurlencode($user->phone_number);
            $sms = MoolreService::sendMessage(
                $user->phone_number,
                'Use this link to reset your Blue Space password: '.$resetUrl
                    .' This link expires in 60 minutes. If you did not request this, ignore this message.',
            );

            if (! $sms instanceof Response || ! $sms->successful()) {
                DB::table('phone_password_reset_tokens')
                    ->where('user_id', $user->id)
                    ->where('token_hash', $tokenHash)
                    ->delete();
                Log::error('Password reset SMS was rejected by the provider.', ['user_id' => $user->id]);

                return response()->json([
                    'success' => false,
                    'message' => 'Unable to send a reset link right now. Please try again later.',
                ], 502);
            }

            return response()->json(['success' => true, 'message' => $message]);
        } catch (ConnectionException $exception) {
            DB::table('phone_password_reset_tokens')
                ->where('user_id', $user->id)
                ->where('token_hash', $tokenHash)
                ->delete();
            Log::error('Password reset SMS failed.', ['exception' => $exception, 'user_id' => $user->id]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to send a reset link right now. Please try again later.',
            ], 502);
        }
    }
}
