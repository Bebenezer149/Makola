<?php

namespace App\Console\Commands;

use App\Models\AdminAccount;
use App\Models\AdminActivityLog;
use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;

class BootstrapFirstAdmin extends Command
{
    protected $signature = 'admin:bootstrap {--email=} {--phone=}';

    protected $description = 'Verify and create the first platform owner using a one-time SMS code';

    public function handle(): int
    {
        if (AdminAccount::exists()) {
            $this->error('Bootstrap has already been used because an administrator account exists.');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        $phone = preg_replace('/\D+/', '', (string) $this->option('phone'));
        if ($email === '' || $phone === '') {
            $this->error('Provide both --email and --phone for an existing platform account.');

            return self::FAILURE;
        }

        $configuredEmail = (string) config('admin.bootstrap_email');
        $configuredPhone = $this->normalisePhone((string) config('admin.bootstrap_phone'));
        if ($email !== $configuredEmail || $this->normalisePhone($phone) !== $configuredPhone) {
            $this->error('The supplied identity does not match the configured first-owner account.');

            return self::FAILURE;
        }

        $user = User::where('email', $configuredEmail)->get()->first(
            fn (User $candidate) => $this->normalisePhone((string) $candidate->phone_number) === $configuredPhone
        );

        if (! $user) {
            $this->error('No existing account matches that email and phone number.');

            return self::FAILURE;
        }

        if ($user->suspended_at) {
            $this->error('The selected account is suspended and cannot become the first administrator.');

            return self::FAILURE;
        }

        $sentAt = now();
        try {
            $otp = (string) random_int(100000, 999999);
            $response = MoolreService::sendMessage(
                $user->phone_number,
                'Your Blue Space administrator setup code is '.$otp
                    .'. It expires in 10 minutes. Do not share it.',
            );
        } catch (ConnectionException $exception) {
            report($exception);
            $this->error('Could not send the verification code. Check SMS configuration and retry.');

            return self::FAILURE;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            $this->error('Could not send the verification code. Check SMS configuration and retry.');

            return self::FAILURE;
        }

        $code = $this->secret('Enter the six-digit code sent to '.$this->maskPhone($user->phone_number));
        if (! \is_string($code) || ! hash_equals($otp, trim($code))
            || now()->greaterThan($sentAt->copy()->addMinutes(10))) {
            $this->error('The verification code is incorrect. Bootstrap was not completed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user) {
            $bootstrapState = DB::table('admin_bootstrap_states')
                ->where('id', 1)
                ->lockForUpdate()
                ->first();

            if (! $bootstrapState || $bootstrapState->consumed || AdminAccount::exists()) {
                throw new \RuntimeException('Bootstrap has already been used.');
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
                'details' => ['role' => 'OWNER'],
            ]);

            DB::table('admin_bootstrap_states')->where('id', 1)->update(['consumed' => true]);
        });

        $this->info('First owner administrator verified and created. Sign in through the configured admin dashboard URL.');

        return self::SUCCESS;
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return '•••'.substr($digits, -4);
    }

    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return str_starts_with($digits, '0') && \strlen($digits) === 10
            ? '233'.substr($digits, 1)
            : $digits;
    }
}
