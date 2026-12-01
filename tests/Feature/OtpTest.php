<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('verifies a user once and does not accept the same otp twice', function () {
    $user = User::create([
        'first_name' => 'Otp',
        'last_name' => 'Vendor',
        'link' => 'otp-vendor',
        'business_name' => 'Otp Vendor',
        'phone_number' => '0200000001',
        'email' => 'otp-vendor@example.com',
        'password' => Hash::make('password'),
    ]);
    Cache::put('otp_0200000001', '123456', now()->addMinutes(10));

    $this->postJson('/api/verify-otp', ['phone' => '0200000001', 'otp' => '123456'])
        ->assertOk()
        ->assertJsonPath('status', true);
    expect($user->fresh()->is_verified)->toBeTruthy();

    $this->postJson('/api/verify-otp', ['phone' => '0200000001', 'otp' => '123456'])
        ->assertOk()
        ->assertJsonPath('message', 'Otp has expired please try again');
});

it('returns not found when no user owns the verified phone number', function () {
    Cache::put('otp_0200000009', '654321', now()->addMinutes(10));

    $this->postJson('/api/verify-otp', ['phone' => '0200000009', 'otp' => '654321'])
        ->assertNotFound();
});
