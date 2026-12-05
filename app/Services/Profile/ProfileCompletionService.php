<?php

namespace App\Services\Profile;

use App\Exceptions\AuthApiException;
use App\Jobs\SendProfileSetupOtpEmail;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserProfileSetupChallenge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProfileCompletionService
{
    public function overview(User $user): array
    {
        $user->loadMissing('profile');
        $profile = $user->profile;
        $checks = [
            'full_name' => $user->name_confirmed_at !== null,
            'email' => filled($user->email) && $user->email_verified_at !== null,
            'password' => filled($user->password),
            'country' => filled($user->country_code),
        ];

        return [
            'completion_percent' => count(array_filter($checks)) * 25,
            'checks' => $checks,
            'full_name' => $user->name_confirmed_at !== null ? $user->name : null,
            'name_locked' => $user->name_confirmed_at !== null,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'has_password' => filled($user->password),
            'country_code' => $user->country_code,
            'country_change_available' => $this->countryChangeAvailable($user, $profile),
            'date_of_birth' => $profile?->date_of_birth?->toDateString(),
            'address' => $profile?->address,
            'email_recovery_available' => blank($user->email) || $user->email_verified_at === null,
        ];
    }

    public function updateDetails(User $user, array $data): array
    {
        DB::transaction(function () use ($user, $data): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if (array_key_exists('full_name', $data)) {
                if ($locked->name_confirmed_at !== null) {
                    throw new AuthApiException(409, 'FULL_NAME_LOCKED', 'Your confirmed full name cannot be changed in the app. Contact support for a legal-name correction.');
                }
                if (($data['confirm_full_name'] ?? false) !== true) {
                    throw new AuthApiException(422, 'FULL_NAME_CONFIRMATION_REQUIRED', 'Confirm that your full name is correct. It cannot be changed after confirmation.');
                }
                $locked->forceFill(['name' => trim($data['full_name']), 'name_confirmed_at' => now()])->save();
            }

            if (array_key_exists('country_code', $data) && strtoupper($data['country_code']) !== strtoupper((string) $locked->country_code)) {
                if (! $this->countryChangeAvailable($locked, $locked->profile)) {
                    throw new AuthApiException(409, 'COUNTRY_CHANGE_LOCKED', 'Country cannot be changed after a previous change or after financial details are configured.');
                }
                $locked->forceFill(['country_code' => strtoupper($data['country_code']), 'country_changed_at' => now()])->save();
            }

            if (array_key_exists('date_of_birth', $data) || array_key_exists('address', $data)) {
                UserProfile::query()->updateOrCreate(
                    ['user_id' => $locked->getKey()],
                    ['date_of_birth' => $data['date_of_birth'] ?? $locked->profile?->date_of_birth, 'address' => $data['address'] ?? $locked->profile?->address]
                );
            }
        });

        return $this->overview($user->fresh());
    }

    public function requestEmail(User $user, string $email): array
    {
        if ($user->email_verified_at !== null) {
            throw new AuthApiException(409, 'EMAIL_ALREADY_VERIFIED', 'Your account already has a verified email address.');
        }
        if (User::withTrashed()->where('email', $email)->where('id', '!=', $user->getKey())->exists()) {
            throw new AuthApiException(409, 'EMAIL_ALREADY_REGISTERED', 'This email address is already registered.');
        }

        return $this->issue($user, UserProfileSetupChallenge::EMAIL_ADD, strtolower($email));
    }

    public function confirmEmail(User $user, array $data): array
    {
        $challenge = $this->consume($user, UserProfileSetupChallenge::EMAIL_ADD, $data);
        $email = strtolower((string) $challenge->target);
        if (User::withTrashed()->where('email', $email)->where('id', '!=', $user->getKey())->exists()) {
            throw new AuthApiException(409, 'EMAIL_ALREADY_REGISTERED', 'This email address is already registered.');
        }
        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();

        return $this->overview($user->fresh());
    }

    public function requestPasswordOtp(User $user): array
    {
        if (blank($user->email) || $user->email_verified_at === null) {
            throw new AuthApiException(409, 'VERIFIED_EMAIL_REQUIRED', 'Add and verify an email address before creating or changing a password.');
        }

        return $this->issue($user, UserProfileSetupChallenge::PASSWORD_SET, (string) $user->email);
    }

    public function updatePassword(User $user, array $data): array
    {
        if (filled($user->password) && ! Hash::check((string) ($data['current_password'] ?? ''), (string) $user->password)) {
            throw new AuthApiException(422, 'CURRENT_PASSWORD_INVALID', 'The current password is incorrect.');
        }
        $this->consume($user, UserProfileSetupChallenge::PASSWORD_SET, $data);
        $user->forceFill(['password' => $data['password']])->save();

        return $this->overview($user->fresh());
    }

    public function requestRecovery(User $user, string $email, Request $request): array
    {
        if ($user->email_verified_at !== null) {
            throw new AuthApiException(409, 'RECOVERY_NOT_REQUIRED', 'Use your verified email for account recovery.');
        }
        $pending = DB::table('user_email_recovery_requests')->where('user_id', $user->getKey())->where('status', 'PENDING')->exists();
        if ($pending) {
            throw new AuthApiException(409, 'RECOVERY_ALREADY_PENDING', 'An email recovery request is already pending support review.');
        }
        $uuid = (string) Str::uuid();
        DB::table('user_email_recovery_requests')->insert([
            'uuid' => $uuid, 'user_id' => $user->getKey(), 'requested_email' => Crypt::encryptString(strtolower($email)), 'status' => 'PENDING',
            'request_ip' => $request->ip(), 'request_user_agent' => $request->userAgent(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['request_id' => $uuid, 'status' => 'PENDING', 'message' => 'Support will review the recovery request. No account email was changed.'];
    }

    private function issue(User $user, string $purpose, string $target): array
    {
        UserProfileSetupChallenge::query()->where('user_id', $user->getKey())->where('purpose', $purpose)->whereNull('consumed_at')->update(['invalidated_at' => now()]);
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        if (app()->environment('testing') && is_string(config('tradex_profile.testing.fixed_setup_otp'))) {
            $otp = (string) config('tradex_profile.testing.fixed_setup_otp');
        }
        $token = Str::random(64);
        $challenge = UserProfileSetupChallenge::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->getKey(), 'purpose' => $purpose, 'target' => $target,
            'token_hash' => hash('sha256', $token), 'otp_hash' => hash('sha256', $otp), 'expires_at' => now()->addMinutes(10),
        ]);
        $this->sendOtp($target, $otp, $purpose);

        return ['challenge_id' => $challenge->uuid, 'challenge_token' => $token, 'expires_at' => $challenge->expires_at->toIso8601String(), 'next_action' => 'CONFIRM_EMAIL_OTP'];
    }

    private function consume(User $user, string $purpose, array $data): UserProfileSetupChallenge
    {
        $challenge = UserProfileSetupChallenge::query()->where('uuid', $data['challenge_id'])->where('user_id', $user->getKey())->where('purpose', $purpose)->first();
        if (! $challenge || ! hash_equals((string) $challenge->token_hash, hash('sha256', $data['challenge_token'])) || $challenge->consumed_at || $challenge->invalidated_at || $challenge->expires_at->isPast()) {
            throw new AuthApiException(401, 'PROFILE_SETUP_CHALLENGE_INVALID', 'The verification session is invalid or expired.');
        }
        $challenge->increment('attempts');
        if ($challenge->attempts > 5 || ! hash_equals((string) $challenge->otp_hash, hash('sha256', $data['otp_code']))) {
            if ($challenge->attempts >= 5) {
                $challenge->forceFill(['invalidated_at' => now()])->save();
            }
            throw new AuthApiException(422, 'PROFILE_SETUP_OTP_INVALID', 'The verification code is invalid or expired.');
        }
        $challenge->forceFill(['consumed_at' => now()])->save();

        return $challenge;
    }

    private function sendOtp(string $email, string $otp, string $purpose): void
    {
        $driver = strtolower((string) config('tradex_profile.completion_email_driver', 'mail'));

        if ($driver === 'log') {
            Log::info('TradeX profile setup OTP.', ['email' => $email, 'purpose' => $purpose, 'otp' => $otp]);

            return;
        }

        if ($driver !== 'mail') {
            throw new AuthApiException(503, 'PROFILE_SETUP_EMAIL_DRIVER_INVALID', 'Profile email verification is not configured.');
        }

        SendProfileSetupOtpEmail::dispatch($email, $otp, $purpose);
    }

    private function hasFinancialDetails(?UserProfile $profile): bool
    {
        return $profile !== null && collect(['paypal_email', 'binance_email', 'usdt_trc20_address', 'bank_account_number'])->contains(fn ($field) => filled($profile->{$field}));
    }

    private function countryChangeAvailable(User $user, ?UserProfile $profile): bool
    {
        if ($user->country_changed_at !== null || $this->hasFinancialDetails($profile)) {
            return false;
        }

        foreach (['kyc_submissions', 'payment_orders'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('user_id', $user->getKey())->exists()) {
                return false;
            }
        }

        return true;
    }
}
