<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OtpController extends Controller
{
    //
    public function sendOtp(Request $request)
    {
        $validate =  $request->validate([
            'phone' => 'string|required|max:14'
        ]);

        $otp = (string) random_int(100000, 999999);
        Cache::put('otp_' . $validate['phone'], $otp, now()->addMinutes(10));
        $message = "Your OTP is " . $otp . ". Do not share it with anyone.";
        $response = MoolreService::sendMessage($validate['phone'], $message);

        // sendMessage returns the HTTP client response on success and a JsonResponse on failure.
        if (! $response instanceof Response) {
            return response()->json([
                "message" => "Otp could not be sent, please try again"
            ], 502);
        }

        return response()->json([
            "message" => "Otp sent successfully",
            "response" => $response->json()
        ], 200);
    }

    public function verifyOTP(Request $request)
    {
        $validated = $request->validate([
            'otp' => 'required|digits:6',
            'phone' => 'required|string|max:14'
        ]);

        $cacheKey = 'otp_' . $validated['phone'];
        $cachedOtp = Cache::get($cacheKey);

        if (!$cachedOtp) {
            return response()->json([
                "message" => "Otp has expired please try again"
            ]);
        }

        if (! hash_equals((string) $cachedOtp, (string) $validated['otp'])) {
            return response()->json([
                "message" => "Otp is invalid please try again"
            ]);
        }

        // One-time use: consume the code before acting on it.
        Cache::forget($cacheKey);

        $user = User::where('phone_number', $validated['phone'])->first();

        if (! $user) {
            return response()->json([
                "message" => "No account is registered with this phone number"
            ], 404);
        }

        $user->update([
            'is_verified' => true
        ]);

        return response()->json([
            "message" => "Otp verified successfully",
            "status" => $user->is_verified
        ]);
    }
}
