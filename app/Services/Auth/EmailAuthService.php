<?php

namespace App\Services\Auth;

use App\Exceptions\AuthApiException;
use App\Models\AuditLog;
use App\Models\EmailAuthChallenge;
use App\Models\User;
use App\Services\Auth\Registration\RegistrationOtpDeliveryService;
use App\Services\Auth\Social\SocialSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class EmailAuthService
{
    public function __construct(private readonly RegistrationOtpDeliveryService $delivery, private readonly SocialSessionService $sessions) {}

    public function start(string $name, string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        if (User::withTrashed()->where('email', $email)->exists()) {
            throw new AuthApiException(409, 'EMAIL_ALREADY_REGISTERED', 'This email address is already registered.');
        }
        $code = (string) random_int(100000, 999999);
        $token = Str::random(64);
        $challenge = EmailAuthChallenge::query()->create([
            'uuid' => (string) Str::uuid(), 'name' => trim($name), 'email' => $email,
            'password_hash' => Hash::make($password), 'otp_hash' => hash('sha256', $code),
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(10),
        ]);
        $this->delivery->sendSignupEmail($email, $code);
        return ['challenge_id' => $challenge->uuid, 'challenge_token' => $token, 'email' => $email, 'expires_at' => $challenge->expires_at->toISOString(), 'next_action' => 'VERIFY_EMAIL_OTP'];
    }

    public function verify(string $uuid, string $token, string $otp): array
    {
        $challenge = $this->resolve($uuid, $token);
        if ($challenge->verified_at !== null) return ['verified' => true, 'next_action' => 'ACCEPT_AGREEMENTS'];
        if ($challenge->failed_attempts >= 5) throw new AuthApiException(429, 'OTP_ATTEMPTS_EXCEEDED', 'Request a new email verification code.');
        if (! hash_equals($challenge->otp_hash, hash('sha256', $otp))) {
            $challenge->increment('failed_attempts');
            throw new AuthApiException(422, 'INVALID_EMAIL_OTP', 'The email verification code is invalid or expired.');
        }
        $challenge->forceFill(['verified_at' => now()])->save();
        return ['verified' => true, 'next_action' => 'ACCEPT_AGREEMENTS'];
    }

    public function complete(string $uuid, string $token, array $device, Request $request): array
    {
        $challenge = $this->resolve($uuid, $token);
        if ($challenge->verified_at === null) throw new AuthApiException(409, 'EMAIL_VERIFICATION_REQUIRED', 'Verify the email address first.');
        return DB::transaction(function () use ($challenge, $device, $request): array {
            $locked = EmailAuthChallenge::query()->whereKey($challenge->getKey())->lockForUpdate()->firstOrFail();
            if (User::withTrashed()->where('email', $locked->email)->exists()) throw new AuthApiException(409, 'EMAIL_ALREADY_REGISTERED', 'This email address is already registered.');
            $user = User::query()->create([
                'uuid' => (string) Str::uuid(), 'name' => $locked->name, 'email' => $locked->email,
                'email_verified_at' => $locked->verified_at, 'whatsapp_number' => null,
                'password' => $locked->password_hash, 'referral_code' => $this->referralCode(),
                'country_code' => null, 'language_code' => 'en', 'account_type' => 'FREE', 'status' => 'ACTIVE',
            ]);
            $locked->forceFill(['agreements_accepted_at' => now(), 'completed_user_id' => $user->getKey(), 'completed_at' => now()])->save();
            AuditLog::record('USER', $user->getKey(), 'EMAIL_REGISTRATION_AGREEMENTS_ACCEPTED', 'AUTH', 'USER', $user->getKey(), null, ['email_verified' => true], $request->ip(), $request->userAgent());
            return $this->sessions->issue($user, $device, $request, 'EMAIL_REGISTRATION_SUCCESS');
        }, 3);
    }

    private function resolve(string $uuid, string $token): EmailAuthChallenge
    {
        $challenge = EmailAuthChallenge::query()->where('uuid', $uuid)->first();
        if (! $challenge instanceof EmailAuthChallenge || ! hash_equals($challenge->token_hash, hash('sha256', $token)) || $challenge->expires_at->isPast()) throw new AuthApiException(401, 'EMAIL_CHALLENGE_INVALID', 'The email verification session has expired.');
        return $challenge;
    }

    private function referralCode(): string
    {
        do { $code = 'TX'.Str::upper(Str::random(10)); } while (User::withTrashed()->where('referral_code', $code)->exists());
        return $code;
    }
}
