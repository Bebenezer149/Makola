<?php

namespace App\Http\Controllers;

use App\Models\AdminAccount;
use App\Models\AdminActivityLog;
use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminAuthController extends Controller
{
    public function bootstrapStatus()
    {
        return response()->json(['available' => $this->bootstrapIsAvailable()]);
    }

    public function startBootstrap(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! $this->bootstrapIsAvailable()) {
            return response()->json(['message' => 'First-owner setup is unavailable or has already been used.'], 409);
        }

        $email = strtolower($validated['email']);
        $configuredEmail = (string) config('admin.bootstrap_email');
        $configuredPhone = $this->normalisePhone((string) config('admin.bootstrap_phone'));
        $user = User::where('email', $configuredEmail)->first();

        if ($email !== $configuredEmail || ! $user || $user->suspended_at
            || $this->normalisePhone((string) $user->phone_number) !== $configuredPhone
            || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'The owner account credentials are invalid.'], 401);
        }

        $otp = (string) random_int(100000, 999999);
        $challengeId = Str::random(48);
        try {
            $sms = MoolreService::sendMessage(
                $user->phone_number,
                'Your Blue Space first-owner setup code is '.$otp.'. It expires in 10 minutes. Do not share it.',
            );
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        if (! $sms instanceof Response || ! $sms->successful()) {
            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        Cache::put($this->challengeKey('bootstrap', $challengeId), [
            'user_id' => $user->id,
            'otp_hash' => hash('sha256', $otp),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], now()->addMinutes(10));

        return response()->json([
            'message' => 'A verification code has been sent to the owner account phone.',
            'challenge_id' => $challengeId,
        ], 202);
    }

    public function verifyBootstrap(Request $request)
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'otp' => ['required', 'digits:6'],
        ]);

        $key = $this->challengeKey('bootstrap', $validated['challenge_id']);
        $lockKey = $key.':verify-lock';
        if (! Cache::add($lockKey, true, now()->addSeconds(30))) {
            return response()->json(['message' => 'This verification is already being processed.'], 409);
        }

        try {
            return $this->verifyBootstrapChallenge($key, $validated);
        } finally {
            Cache::forget($lockKey);
        }
    }

    private function verifyBootstrapChallenge(string $key, array $validated)
    {
        $challenge = Cache::get($key);
        if (! \is_array($challenge) || ! isset($challenge['otp_hash'], $challenge['user_id'], $challenge['expires_at'])
            || $challenge['expires_at'] < now()->timestamp) {
            Cache::forget($key);

            return response()->json(['message' => 'This verification code has expired. Start setup again.'], 422);
        }

        if (! hash_equals($challenge['otp_hash'], hash('sha256', $validated['otp']))) {
            $challenge['attempts']++;
            if ($challenge['attempts'] >= 5) {
                Cache::forget($key);
            } else {
                Cache::put($key, $challenge, now()->setTimestamp($challenge['expires_at']));
            }

            return response()->json(['message' => 'The verification code is incorrect.'], 422);
        }

        if (! $this->bootstrapIsAvailable()) {
            Cache::forget($key);

            return response()->json(['message' => 'First-owner setup is unavailable or has already been used.'], 409);
        }

        $admin = DB::transaction(function () use ($challenge) {
            $bootstrapState = DB::table('admin_bootstrap_states')
                ->where('id', 1)
                ->lockForUpdate()
                ->first();

            if (! $bootstrapState || $bootstrapState->consumed || AdminAccount::exists()) {
                return null;
            }

            $user = User::whereKey($challenge['user_id'])->lockForUpdate()->first();
            if (! $user || $user->suspended_at
                || strtolower($user->email) !== (string) config('admin.bootstrap_email')
                || $this->normalisePhone((string) $user->phone_number)
                    !== $this->normalisePhone((string) config('admin.bootstrap_phone'))) {
                return null;
            }

            $admin = AdminAccount::create([
                'user_id' => $user->id,
                'role' => 'OWNER',
                'is_active' => true,
            ]);

            AdminActivityLog::create([
                'admin_account_id' => $admin->id,
                'action' => 'owner_bootstrapped',
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'details' => ['role' => 'OWNER', 'method' => 'self_service'],
            ]);

            DB::table('admin_bootstrap_states')->where('id', 1)->update(['consumed' => true]);

            return $admin->load('user');
        });

        Cache::forget($key);
        if (! $admin) {
            return response()->json(['message' => 'First-owner setup is unavailable or has already been used.'], 409);
        }

        return response()->json([
            'token' => $admin->user->createToken('admin-dashboard', ['admin'])->plainTextToken,
            'admin' => $this->adminPayload($admin),
        ], 201);
    }

    private function bootstrapIsAvailable(): bool
    {
        if ((string) config('admin.bootstrap_email') === ''
            || $this->normalisePhone((string) config('admin.bootstrap_phone')) === ''
            || AdminAccount::exists()) {
            return false;
        }

        $state = DB::table('admin_bootstrap_states')->where('id', 1)->first();

        return $state !== null && ! $state->consumed;
    }

    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return str_starts_with($digits, '0') && \strlen($digits) === 10
            ? '233'.substr($digits, 1)
            : $digits;
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = User::where('email', strtolower($validated['email']))->first();
        $admin = $user ? AdminAccount::where('user_id', $user->id)->where('is_active', true)->first() : null;

        if (! $user || ! $admin || $user->suspended_at || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'The provided credentials are invalid.'], 401);
        }

        $otp = (string) random_int(100000, 999999);
        $challengeId = Str::random(48);
        try {
            $sms = MoolreService::sendMessage(
                $user->phone_number,
                'Your Blue Space administrator sign-in code is '.$otp.'. It expires in 5 minutes. Do not share it.',
            );
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        if (! $sms instanceof Response || ! $sms->successful()) {
            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        Cache::put($this->challengeKey('login', $challengeId), [
            'admin_account_id' => $admin->id,
            'otp_hash' => hash('sha256', $otp),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5)->timestamp,
        ], now()->addMinutes(5));

        return response()->json([
            'message' => 'A verification code has been sent to your registered phone.',
            'challenge_id' => $challengeId,
        ], 202);
    }

    public function verifyLogin(Request $request)
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'otp' => ['required', 'digits:6'],
        ]);

        $key = $this->challengeKey('login', $validated['challenge_id']);
        $lockKey = $key.':verify-lock';
        if (! Cache::add($lockKey, true, now()->addSeconds(30))) {
            return response()->json(['message' => 'This verification is already being processed.'], 409);
        }

        try {
            return $this->verifyLoginChallenge($key, $validated);
        } finally {
            Cache::forget($lockKey);
        }
    }

    private function verifyLoginChallenge(string $key, array $validated)
    {
        $challenge = Cache::get($key);
        if (! \is_array($challenge) || ! isset($challenge['otp_hash'], $challenge['admin_account_id'], $challenge['expires_at'])
            || $challenge['expires_at'] < now()->timestamp) {
            Cache::forget($key);
            return response()->json(['message' => 'This verification code has expired. Sign in again.'], 422);
        }

        if (! hash_equals($challenge['otp_hash'], hash('sha256', $validated['otp']))) {
            $challenge['attempts']++;
            if ($challenge['attempts'] >= 5) {
                Cache::forget($key);
            } else {
                Cache::put($key, $challenge, now()->setTimestamp($challenge['expires_at']));
            }

            return response()->json(['message' => 'The verification code is incorrect.'], 422);
        }

        Cache::forget($key);
        $admin = AdminAccount::with('user')
            ->whereKey($challenge['admin_account_id'])
            ->where('is_active', true)
            ->first();

        if (! $admin || ! $admin->user || $admin->user->suspended_at) {
            return response()->json(['message' => 'Administrator access is unavailable.'], 403);
        }

        AdminActivityLog::create([
            'admin_account_id' => $admin->id,
            'action' => 'admin_signed_in',
            'subject_type' => 'user',
            'subject_id' => $admin->user_id,
        ]);

        return response()->json([
            'token' => $admin->user->createToken('admin-dashboard', ['admin'])->plainTextToken,
            'admin' => $this->adminPayload($admin),
        ]);
    }

    public function logout(Request $request)
    {
        $admin = $request->attributes->get('adminAccount');
        AdminActivityLog::create([
            'admin_account_id' => $admin->id,
            'action' => 'admin_signed_out',
            'subject_type' => 'user',
            'subject_id' => $request->user()->id,
        ]);
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request)
    {
        return response()->json([
            'admin' => $this->adminPayload($request->attributes->get('adminAccount')),
        ]);
    }

    public function startInvitation(Request $request)
    {
        $actor = $request->attributes->get('adminAccount');
        if ($actor->role !== 'OWNER') {
            return response()->json(['message' => 'Only the owner can onboard administrators.'], 403);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'role' => ['required', 'in:ADMIN,SUPPORT,ANALYST'],
        ]);
        $user = User::where('email', strtolower($validated['email']))->first();
        $phoneDigits = preg_replace('/\D+/', '', $validated['phone']);
        $registeredPhone = $user ? preg_replace('/\D+/', '', (string) $user->phone_number) : '';
        $localPhone = str_starts_with($phoneDigits, '0') && \strlen($phoneDigits) === 10
            ? '233'.substr($phoneDigits, 1)
            : $phoneDigits;

        if (! $user || ($registeredPhone !== $phoneDigits && $registeredPhone !== $localPhone)) {
            return response()->json(['message' => 'No account matches that email and registered phone.'], 404);
        }
        if ($user->suspended_at || AdminAccount::where('user_id', $user->id)->exists()) {
            return response()->json(['message' => 'This account cannot be onboarded as an administrator.'], 409);
        }

        $otp = (string) random_int(100000, 999999);
        $challengeId = Str::random(48);
        try {
            $sms = MoolreService::sendMessage(
                $user->phone_number,
                'Your Blue Space administrator onboarding code is '.$otp.'. It expires in 10 minutes. Do not share it.',
            );
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        if (! $sms instanceof Response || ! $sms->successful()) {
            return response()->json(['message' => 'Could not send the verification code. Please try again.'], 502);
        }

        Cache::put($this->challengeKey('invite', $challengeId), [
            'actor_admin_id' => $actor->id,
            'user_id' => $user->id,
            'role' => $validated['role'],
            'otp_hash' => hash('sha256', $otp),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ], now()->addMinutes(10));

        return response()->json([
            'message' => 'A verification code has been sent to the new administrator.',
            'challenge_id' => $challengeId,
        ], 202);
    }

    public function verifyInvitation(Request $request)
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'otp' => ['required', 'digits:6'],
        ]);

        $key = $this->challengeKey('invite', $validated['challenge_id']);
        $lockKey = $key.':verify-lock';
        if (! Cache::add($lockKey, true, now()->addSeconds(30))) {
            return response()->json(['message' => 'This verification is already being processed.'], 409);
        }

        try {
            return $this->verifyInvitationChallenge($key, $validated);
        } finally {
            Cache::forget($lockKey);
        }
    }

    private function verifyInvitationChallenge(string $key, array $validated)
    {
        $challenge = Cache::get($key);
        if (! \is_array($challenge) || ! isset($challenge['otp_hash'], $challenge['actor_admin_id'], $challenge['user_id'], $challenge['role'], $challenge['expires_at'])
            || $challenge['expires_at'] < now()->timestamp) {
            Cache::forget($key);
            return response()->json(['message' => 'This verification code has expired. Start onboarding again.'], 422);
        }

        if (! hash_equals($challenge['otp_hash'], hash('sha256', $validated['otp']))) {
            $challenge['attempts']++;
            if ($challenge['attempts'] >= 5) {
                Cache::forget($key);
            } else {
                Cache::put($key, $challenge, now()->setTimestamp($challenge['expires_at']));
            }

            return response()->json(['message' => 'The verification code is incorrect.'], 422);
        }

        $actor = AdminAccount::whereKey($challenge['actor_admin_id'])
            ->where('role', 'OWNER')
            ->where('is_active', true)
            ->first();
        if (! $actor) {
            Cache::forget($key);

            return response()->json(['message' => 'Administrator access is unavailable.'], 403);
        }

        $user = User::find($challenge['user_id']);
        if (! $user || $user->suspended_at || AdminAccount::where('user_id', $user->id)->exists()) {
            Cache::forget($key);

            return response()->json(['message' => 'This account can no longer be onboarded.'], 409);
        }

        $newAdmin = DB::transaction(function () use ($actor, $challenge, $user) {
            $lockedActor = AdminAccount::whereKey($actor->id)->lockForUpdate()->first();
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedActor || $lockedActor->role !== 'OWNER' || ! $lockedActor->is_active) {
                return null;
            }
            if (! $lockedUser || $lockedUser->suspended_at || AdminAccount::where('user_id', $lockedUser->id)->exists()) {
                return null;
            }

            $newAdmin = AdminAccount::create([
                'user_id' => $lockedUser->id,
                'role' => $challenge['role'],
                'created_by' => $lockedActor->id,
            ]);
            AdminActivityLog::create([
                'admin_account_id' => $lockedActor->id,
                'action' => 'admin_onboarded',
                'subject_type' => 'admin_account',
                'subject_id' => $newAdmin->id,
                'details' => ['user_id' => $lockedUser->id, 'role' => $newAdmin->role],
            ]);

            return $newAdmin;
        });

        Cache::forget($key);
        if (! $newAdmin) {
            return response()->json(['message' => 'This account can no longer be onboarded.'], 409);
        }

        return response()->json([
            'message' => 'Administrator account onboarded.',
            'admin' => $this->adminPayload($newAdmin->load('user')),
        ], 201);
    }

    private function adminPayload(AdminAccount $admin): array
    {
        return [
            'id' => $admin->id,
            'role' => $admin->role,
            'is_active' => $admin->is_active,
            'user' => [
                'id' => $admin->user->id,
                'first_name' => $admin->user->first_name,
                'last_name' => $admin->user->last_name,
                'email' => $admin->user->email,
            ],
        ];
    }

    private function challengeKey(string $kind, string $challengeId): string
    {
        return 'admin:'.$kind.':'.hash('sha256', $challengeId);
    }
}
