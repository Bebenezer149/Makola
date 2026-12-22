<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\PlatformEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function registerVendor(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'business_name' => 'required|string|max:255',
            'email' => 'required|email|unique:users',
            'phone_number' => 'required|string|unique:users',
            'role' => 'required|string|in:SELLER',
            'password' => 'required|string|min:8|confirmed',

        ]);

        $link = Str::slug($validated['business_name']);
        $count = 1;

        $originalLink = $link;

        while (User::where('link', $link)->exists()) {
            $link = $originalLink . '-' . $count;
            $count++;
        }


        $validated['password'] = Hash::make(
            $validated['password']
        );

        $user = User::create([
            'link' => $link,
            ...$validated
        ]);
        PlatformEvent::record($user->store_type === 'MICRO_STORE' ? 'reseller_registered' : 'seller_registered', $user->id);

        $token = $user->createToken('vendor-token')->plainTextToken;
        return response()->json([
            'message' => 'User Created Successfully',
            'user' => $user,
            'token' => $token
        ]);
    }

    public function loginVendor(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (!$user || $user->role !== 'SELLER' || $user->suspended_at || !Hash::check($credentials['password'], $user->password)) {

            return response()->json([
                'message' => 'Invalid credentials',

            ], 401);
        }

        $token = $user->createToken('vendor-token')->plainTextToken;
        PlatformEvent::record('user_logged_in', $user->id);

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'user' => $user
        ]);
    }

    public function logoutVendor(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated'
            ], 401);
        }

        $user->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully'
        ]);
    }

    public function updateUser(Request $request)
    {
        $user = $request->user();
        $rules = [
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone_number' => 'nullable|string|max:20|unique:users,phone_number,' . $user->id,
            'email' => 'nullable|email|max:255|unique:users,email,' . $user->id,
        ];

        if ($user->role === 'BUYER') {
            $rules['business_name'] = 'prohibited';
            $rules['store_type'] = 'prohibited';
            $rules['business_location'] = 'prohibited';
            $rules['business_latitude'] = 'prohibited';
            $rules['business_longitude'] = 'prohibited';
            $rules['profile_picture'] = 'prohibited';
            $rules['banner'] = 'prohibited';
        } else {
            $rules['business_name'] = 'nullable|string|max:255';
            $rules['store_type'] = 'sometimes|required|in:ENTERPRISE,MICRO_STORE';
            $rules['business_location'] = 'nullable|string|max:500';
            $rules['business_latitude'] = 'nullable|numeric|between:-90,90';
            $rules['business_longitude'] = 'nullable|numeric|between:-180,180';
            $rules['profile_picture'] = 'nullable|url|max:2048';
            $rules['banner'] = 'nullable|url|max:2048';
        }

        $validated = $request->validate($rules);

        // Handle business_name update to regenerate link
        if (isset($validated['business_name']) && $validated['business_name'] !== $user->business_name) {
            $link = Str::slug($validated['business_name']);
            $count = 1;
            $originalLink = $link;

            while (User::where('link', $link)->where('id', '<>', $user->id)->exists()) {
                $link = $originalLink . '-' . $count;
                $count++;
            }
            $validated['link'] = $link;
        }

        $user->update($validated);

        return response()->json([
            'message' => "User updated successfully",
            'data' => $user
        ]);
    }

    public function fetchUser(Request $request)
    {
        $check = $request->user();
        if (!$check) {
            return response()->json([
                'message' => "Unauthenticated"
            ], 401);
        }

        $user = User::find($check->id);

        return response()->json([
            "message" => "User retrieved",
            "user" => $user
        ]);
    }

    public function registerBuyer(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'phone_number' => 'required|string|max:20|unique:users,phone_number',
            'password' => 'required|string|min:8',
            'email' => 'nullable|email|max:255|unique:users,email',
        ]);

        $validated['password'] = Hash::make($validated['password']);
        $user = User::create([
            ...$validated,
            'business_name' => null,
            'role' => 'BUYER',
        ]);
        return response()->json([
            'message' => 'Buyer account created successfully.',
            'user' => $user,
            'token' => $user->createToken('buyer-token')->plainTextToken,
        ], 201);
    }

    public function loginBuyer(Request $request)
    {
        $credentials = $request->validate([
            'phone_number' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('phone_number', $credentials['phone_number'])
            ->where('role', 'BUYER')
            ->first();

        if (!$user || $user->suspended_at || !Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        PlatformEvent::record('user_logged_in', $user->id);
        if ($user->orders()->exists()) PlatformEvent::record('returning_customer', $user->id);
        if ($user->orders()->exists()) PlatformEvent::record('returning_customer', $user->id);

        return response()->json([
            'message' => 'Login successful',
            'token' => $user->createToken('buyer-token')->plainTextToken,
            'user' => $user,
        ]);
    }
}
