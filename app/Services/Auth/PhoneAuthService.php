<?php

namespace App\Services\Auth;

use App\Exceptions\AuthApiException;
use App\Models\AuditLog;
use App\Models\PhoneAuthChallenge;
use App\Models\User;
use App\Models\UserSocialAccount;
use App\Services\Auth\Registration\RegistrationOtpDeliveryService;
use App\Services\Auth\Social\SocialProviderVerifier;
use App\Services\Auth\Social\SocialSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PhoneAuthService
{
    public function __construct(
        private readonly RegistrationOtpDeliveryService $delivery,
        private readonly SocialSessionService $sessions,
        private readonly SocialProviderVerifier $socialProviders,
    ) {}

    public function start(string $phone, string $countryCode): array
    {
        $normalized = '+'.ltrim(preg_replace('/\D+/', '', $phone) ?? '', '0');
        if (! preg_match('/^\+[1-9]\d{7,14}$/', $normalized)) {
            throw new AuthApiException(422, 'INVALID_MOBILE_NUMBER', 'Enter a valid international mobile number.');
        }

        $code = (string) random_int(100000, 999999);
        $token = Str::random(64);
        $challenge = PhoneAuthChallenge::query()->create([
            'uuid' => (string) Str::uuid(),
            'phone' => $normalized,
            'country_code' => strtoupper($countryCode),
            'otp_hash' => hash('sha256', $code),
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->delivery->sendWhatsApp($normalized, $code);

        return [
            'challenge_id' => $challenge->uuid,
            'challenge_token' => $token,
            'phone' => $normalized,
            'expires_at' => $challenge->expires_at->toISOString(),
            'next_action' => 'VERIFY_MOBILE_OTP',
        ];
    }

    public function verify(string $uuid, string $token, string $otp): array
    {
        $challenge = $this->resolve($uuid, $token);
        if ($challenge->verified_at !== null) {
            return ['verified' => true, 'next_action' => 'ACCEPT_AGREEMENTS'];
        }
        if ($challenge->failed_attempts >= 5) {
            throw new AuthApiException(429, 'OTP_ATTEMPTS_EXCEEDED', 'Request a new mobile verification code.');
        }
        if (! hash_equals($challenge->otp_hash, hash('sha256', $otp))) {
            $challenge->increment('failed_attempts');
            throw new AuthApiException(422, 'INVALID_MOBILE_OTP', 'The mobile verification code is invalid or expired.');
        }
        $challenge->forceFill(['verified_at' => now()])->save();

        return ['verified' => true, 'next_action' => 'ACCEPT_AGREEMENTS'];
    }

    public function complete(
        string $uuid,
        string $token,
        array $device,
        Request $request,
        ?string $googleCredential = null,
        ?string $password = null
    ): array {
        $challenge = $this->resolve($uuid, $token);
        if ($challenge->verified_at === null) {
            throw new AuthApiException(409, 'MOBILE_VERIFICATION_REQUIRED', 'Verify the mobile number first.');
        }

        $identity = $googleCredential !== null
            ? $this->socialProviders->verify('google', $googleCredential)
            : null;

        return DB::transaction(function () use ($challenge, $device, $request, $identity, $password): array {
            $locked = PhoneAuthChallenge::query()->whereKey($challenge->getKey())->lockForUpdate()->firstOrFail();
            $user = User::query()->where('whatsapp_number', $locked->phone)->first();
            $created = false;
            if ($user instanceof User && $identity === null && filled($user->password)) {
                throw new AuthApiException(409, 'PHONE_ALREADY_REGISTERED', 'This mobile number is already registered. Use Sign In.');
            }
            if (! $user instanceof User) {
                if ($identity?->email !== null && User::withTrashed()->where('email', $identity->email)->exists()) {
                    throw new AuthApiException(409, 'EMAIL_ALREADY_REGISTERED', 'This Google email is already registered. Use Sign In.');
                }
                $user = User::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'name' => $identity?->name ?: 'TradeX Member '.substr($locked->phone, -4),
                    'email' => $identity?->email,
                    'email_verified_at' => $identity?->emailVerified ? now() : null,
                    'whatsapp_number' => $locked->phone,
                    'whatsapp_verified_at' => $locked->verified_at,
                    'password' => $identity === null ? $password : null,
                    'referral_code' => $this->referralCode(),
                    'country_code' => $locked->country_code,
                    'language_code' => 'en',
                    'account_type' => 'FREE',
                    'status' => 'ACTIVE',
                ]);
                $created = true;
            } elseif ($identity === null) {
                // Accounts created by the earlier passwordless mobile flow can
                // securely enroll a password only after proving ownership with SMS OTP.
                $user->forceFill([
                    'password' => $password,
                    'whatsapp_verified_at' => $locked->verified_at,
                ])->save();
            }

            if ($identity !== null) {
                $social = UserSocialAccount::query()->where('provider', 'google')->where('provider_user_id', $identity->subject)->first();
                if ($social !== null && (int) $social->user_id !== (int) $user->getKey()) {
                    throw new AuthApiException(409, 'SOCIAL_ACCOUNT_ALREADY_LINKED', 'This Google account is linked to another TradeX account.');
                }
                if ($social === null) {
                    UserSocialAccount::query()->create([
                        'uuid' => (string) Str::uuid(), 'user_id' => $user->getKey(), 'provider' => 'google',
                        'provider_user_id' => $identity->subject, 'provider_email' => $identity->email,
                        'linked_at' => now(), 'last_login_at' => now(),
                    ]);
                }
            }

            $locked->forceFill([
                'agreements_accepted_at' => now(),
                'completed_user_id' => $user->getKey(),
                'completed_at' => now(),
            ])->save();

            AuditLog::record('USER', $user->getKey(), 'PHONE_AUTH_AGREEMENTS_ACCEPTED', 'AUTH', 'USER', $user->getKey(), null, [
                'phone_verified' => true,
                'account_created' => $created,
                'google_linked' => $identity !== null,
            ], $request->ip(), $request->userAgent());

            return $this->sessions->issue($user, $device, $request, $created ? 'PHONE_REGISTRATION_SUCCESS' : 'PHONE_LOGIN_SUCCESS');
        }, 3);
    }

    public function login(string $phone, string $password, array $device, Request $request): array
    {
        $normalized = '+'.ltrim(preg_replace('/\D+/', '', $phone) ?? '', '0');
        $lockoutKey = 'api-phone-login|'.hash('sha256', $normalized);
        $maximumAttempts = max(1, (int) config('tradex_auth.rate_limits.login_failed_attempts', 5));

        if (RateLimiter::tooManyAttempts($lockoutKey, $maximumAttempts)) {
            throw new AuthApiException(429, 'ACCOUNT_LOGIN_LOCKED', 'Too many failed login attempts. Try again later.');
        }

        $user = User::query()->where('whatsapp_number', $normalized)->first();
        if (! $user instanceof User || blank($user->password) || ! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($lockoutKey, max(1, (int) config('tradex_auth.rate_limits.login_lockout_seconds', 900)));
            throw new AuthApiException(401, 'INVALID_CREDENTIALS', 'The mobile number or password is incorrect.');
        }
        if (! $user->canLogin()) {
            throw new AuthApiException(403, 'ACCOUNT_NOT_ACTIVE', 'This account is not allowed to login.');
        }

        RateLimiter::clear($lockoutKey);

        return $this->sessions->issue($user, $device, $request, 'PHONE_PASSWORD_LOGIN_SUCCESS');
    }

    private function resolve(string $uuid, string $token): PhoneAuthChallenge
    {
        $challenge = PhoneAuthChallenge::query()->where('uuid', $uuid)->first();
        if (! $challenge instanceof PhoneAuthChallenge
            || ! hash_equals($challenge->token_hash, hash('sha256', $token))
            || $challenge->expires_at->isPast()) {
            throw new AuthApiException(401, 'PHONE_CHALLENGE_INVALID', 'The mobile verification session has expired.');
        }

        return $challenge;
    }

    private function referralCode(): string
    {
        do {
            $code = 'TX'.Str::upper(Str::random(10));
        } while (User::withTrashed()->where('referral_code', $code)->exists());

        return $code;
    }
}
