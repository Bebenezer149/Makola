<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

class PasswordResetTest extends \Tests\TestCase
{
    use RefreshDatabase;

    public function test_password_reset_link_is_sent_to_the_registered_phone_and_reset_uses_phone_identifier(): void
    {
        $user = User::create([
            'first_name' => 'Phone',
            'last_name' => 'Reset',
            'business_name' => null,
            'phone_number' => '0241234567',
            'role' => 'BUYER',
            'password' => Hash::make('old-password'),
        ]);
        Http::fake(['*' => Http::response(['status' => 'sent'], 200)]);

        $this->postJson('/api/forgot-password', ['phone_number' => '0241234567'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'If an account exists for this phone, a reset link has been sent.');

        Http::assertSent(function ($request) use ($user) {
            $message = $request['messages'][0]['message'];
            preg_match('/(https?:\/\/\S+)/', $message, $matches);
            if (! isset($matches[1])) {
                return false;
            }

            $url = parse_url($matches[1]);
            parse_str($url['query'] ?? '', $query);

            return $request['messages'][0]['recipient'] === $user->phone_number
                && ($query['phone'] ?? null) === $user->phone_number
                && isset($query['token']);
        });

        $message = Http::recorded()->first()[0]['messages'][0]['message'];
        preg_match('/(https?:\/\/\S+)/', $message, $matches);
        $query = [];
        parse_str(parse_url($matches[1], PHP_URL_QUERY) ?: '', $query);

        $this->postJson('/api/reset-password', [
            'token' => $query['token'],
            'phone_number' => $user->phone_number,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
    }

    public function test_a_reset_token_can_only_be_used_once(): void
    {
        $user = User::create([
            'first_name' => 'Phone',
            'last_name' => 'Reset',
            'business_name' => null,
            'phone_number' => '0241234568',
            'role' => 'BUYER',
            'password' => Hash::make('old-password'),
        ]);
        Http::fake(['*' => Http::response(['status' => 'sent'], 200)]);

        $this->postJson('/api/forgot-password', ['phone_number' => $user->phone_number])->assertOk();
        $message = Http::recorded()->first()[0]['messages'][0]['message'];
        preg_match('/(https?:\/\/\S+)/', $message, $matches);
        parse_str(parse_url($matches[1], PHP_URL_QUERY) ?: '', $query);
        $payload = [
            'token' => $query['token'],
            'phone_number' => $user->phone_number,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ];

        $this->postJson('/api/reset-password', $payload)->assertOk();
        $this->postJson('/api/reset-password', $payload)->assertBadRequest();
    }

    public function test_unknown_phone_receives_generic_response_without_sending_sms(): void
    {
        Http::fake();

        $this->postJson('/api/forgot-password', ['phone_number' => '0240000099'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'If an account exists for this phone, a reset link has been sent.');

        Http::assertNothingSent();
    }
}
