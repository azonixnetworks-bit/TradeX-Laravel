<?php

namespace App\Services\Auth;

use App\Exceptions\AuthApiException;
use App\Models\AuditLog;
use App\Models\PhoneAuthChallenge;
use App\Models\PhoneLoginChallenge;
use App\Models\User;
use App\Models\UserSocialAccount;
use App\Services\Auth\Registration\RegistrationOtpDeliveryService;
use App\Services\Auth\Social\SocialProviderVerifier;
use App\Services\Auth\Social\SocialSessionService;
use App\Services\Security\UserDeviceSecurityService;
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
        private readonly TotpService $totp,
        private readonly UserDeviceSecurityService $deviceSecurity,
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
        $user = User::query()->findOrFail($challenge->user_id);
        $validCode = false;
        if ($challenge->verification_method === 'TOTP') {
            try {
                $this->totp->consume($user, $otp);
                $validCode = true;
            } catch (AuthApiException $exception) {
                if (! in_array($exception->apiCode, ['INVALID_TOTP', 'TOTP_REPLAYED'], true)) {
                    throw $exception;
                }
            }
        } else {
            $validCode = filled($challenge->otp_hash)
                && hash_equals((string) $challenge->otp_hash, hash('sha256', $otp));
        }

        if (! $validCode) {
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

        try {
            return $this->sessions->issue($user, $device, $request, 'PHONE_PASSWORD_LOGIN_SUCCESS');
        } catch (AuthApiException $exception) {
            if ($exception->apiCode !== 'DEVICE_LIMIT_REACHED') {
                throw $exception;
            }

            $installationHash = hash('sha256', strtolower(trim((string) $device['installation_id'])));

            return $this->issueLoginChallenge($user, $installationHash);
        }
    }

    public function verifyLogin(
        string $uuid,
        string $token,
        string $otp,
        string $replacedDeviceUuid,
        array $device,
        Request $request,
    ): array {
        $challenge = PhoneLoginChallenge::query()->where('uuid', $uuid)->first();
        $installationHash = hash('sha256', strtolower(trim((string) $device['installation_id'])));

        if (! $challenge instanceof PhoneLoginChallenge
            || ! hash_equals($challenge->token_hash, hash('sha256', $token))
            || ! hash_equals($challenge->installation_id_hash, $installationHash)) {
            throw new AuthApiException(401, 'PHONE_LOGIN_CHALLENGE_INVALID', 'The device verification session is invalid.');
        }
        if ($challenge->locked_until?->isFuture()) {
            throw new AuthApiException(429, 'PHONE_LOGIN_LOCKED', 'Too many attempts. Try again after '.$challenge->locked_until->toIso8601String().'.');
        }
        if ($challenge->expires_at->isPast() || $challenge->completed_at !== null) {
            throw new AuthApiException(401, 'PHONE_LOGIN_CHALLENGE_EXPIRED', 'The device verification code has expired.');
        }
        $user = User::query()->findOrFail($challenge->user_id);
        $validCode = false;
        if ($challenge->verification_method === 'TOTP') {
            try {
                $this->totp->consume($user, $otp);
                $validCode = true;
            } catch (AuthApiException $exception) {
                if (! in_array($exception->apiCode, ['INVALID_TOTP', 'TOTP_REPLAYED'], true)) {
                    throw $exception;
                }
            }
        } else {
            $validCode = filled($challenge->otp_hash)
                && hash_equals((string) $challenge->otp_hash, hash('sha256', $otp));
        }

        if (! $validCode) {
            $attempts = $challenge->failed_attempts + 1;
            $updates = ['failed_attempts' => $attempts];
            if ($attempts >= 3) {
                $updates['locked_until'] = now()->addHours(36);
            }
            $challenge->forceFill($updates)->save();
            throw new AuthApiException(
                $attempts >= 3 ? 429 : 422,
                $attempts >= 3 ? 'PHONE_LOGIN_LOCKED' : 'INVALID_MOBILE_OTP',
                $attempts >= 3
                    ? 'Too many attempts. Try again after '.$challenge->fresh()->locked_until->toIso8601String().'.'
                    : 'The mobile verification code is invalid. '.(3 - $attempts).' attempts remaining.',
            );
        }

        if (! $user->canLogin()) {
            throw new AuthApiException(403, 'ACCOUNT_NOT_ACTIVE', 'This account is not allowed to login.');
        }

        $selectedDevice = $user->devices()
            ->where('uuid', $replacedDeviceUuid)
            ->where('device_slot', 'MOBILE')
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->first();

        if ($selectedDevice === null) {
            throw new AuthApiException(422, 'REPLACEMENT_DEVICE_INVALID', 'Select an active mobile device to replace.');
        }

        $this->deviceSecurity->replaceDevice(
            $user,
            $replacedDeviceUuid,
            $device,
            'Replaced after verified mobile password login.',
            $request->ip(),
            $request->userAgent(),
        );

        $challenge->forceFill(['verified_at' => now(), 'completed_at' => now()])->save();

        return $this->sessions->issue($user, $device, $request, 'PHONE_NEW_DEVICE_LOGIN_SUCCESS', [
            'device_replacement' => true,
            'verification_method' => $challenge->verification_method,
        ]);
    }

    private function issueLoginChallenge(User $user, string $installationHash): array
    {
        if ($user->hasConfirmedTotp()) {
            return $this->issueTotpLoginChallenge($user, $installationHash);
        }

        $challenge = PhoneLoginChallenge::query()
            ->where('user_id', $user->getKey())
            ->where('installation_id_hash', $installationHash)
            ->latest('id')
            ->first();

        if ($challenge instanceof PhoneLoginChallenge && $challenge->locked_until?->isFuture()) {
            throw new AuthApiException(429, 'PHONE_LOGIN_LOCKED', 'SMS verification is locked until '.$challenge->locked_until->toIso8601String().'.');
        }

        $windowExpired = ! $challenge instanceof PhoneLoginChallenge
            || $challenge->window_started_at->lte(now()->subHours(36));
        if ($windowExpired) {
            $challenge = null;
        } elseif ($challenge->last_sent_at->gt(now()->subSeconds(60))) {
            throw new AuthApiException(429, 'OTP_RESEND_COOLDOWN', 'Wait 60 seconds before requesting another code.');
        } elseif ($challenge->send_count >= 3) {
            $challenge->forceFill(['locked_until' => $challenge->window_started_at->copy()->addHours(36)])->save();
            throw new AuthApiException(429, 'PHONE_LOGIN_LOCKED', 'SMS verification is locked until '.$challenge->locked_until->toIso8601String().'.');
        }

        $code = (string) random_int(100000, 999999);
        $token = Str::random(64);
        $now = now();
        if (! $challenge instanceof PhoneLoginChallenge) {
            $challenge = PhoneLoginChallenge::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'phone' => $user->whatsapp_number,
                'installation_id_hash' => $installationHash,
                'token_hash' => hash('sha256', $token),
                'otp_hash' => hash('sha256', $code),
                'send_count' => 1,
                'window_started_at' => $now,
                'last_sent_at' => $now,
                'expires_at' => $now->copy()->addMinutes(10),
            ]);
        } else {
            $challenge->forceFill([
                'uuid' => (string) Str::uuid(),
                'token_hash' => hash('sha256', $token),
                'otp_hash' => hash('sha256', $code),
                'send_count' => $challenge->send_count + 1,
                'last_sent_at' => $now,
                'expires_at' => $now->copy()->addMinutes(10),
                'verified_at' => null,
                'completed_at' => null,
            ])->save();
        }

        $this->delivery->sendWhatsApp((string) $user->whatsapp_number, $code);

        return [
            'verification_required' => true,
            'device_replacement_required' => true,
            'challenge_id' => $challenge->uuid,
            'challenge_token' => $token,
            'phone' => $challenge->phone,
            'verification_method' => 'SMS',
            'expires_at' => $challenge->expires_at->toISOString(),
            'attempts_remaining' => 3,
            'sms_sends_remaining' => max(0, 3 - $challenge->send_count),
            'next_action' => 'VERIFY_NEW_DEVICE_SMS_OTP',
            'devices' => $this->replaceableDevices($user),
        ];
    }

    private function issueTotpLoginChallenge(User $user, string $installationHash): array
    {
        $active = PhoneLoginChallenge::query()
            ->where('user_id', $user->getKey())
            ->where('installation_id_hash', $installationHash)
            ->where('verification_method', 'TOTP')
            ->latest('id')
            ->first();

        if ($active instanceof PhoneLoginChallenge && $active->locked_until?->isFuture()) {
            throw new AuthApiException(429, 'PHONE_LOGIN_LOCKED', 'Device verification is locked until '.$active->locked_until->toIso8601String().'.');
        }

        $token = Str::random(64);
        $now = now();
        if ($active instanceof PhoneLoginChallenge
            && $active->window_started_at->gt($now->copy()->subHours(36))) {
            $active->forceFill([
                'uuid' => (string) Str::uuid(),
                'token_hash' => hash('sha256', $token),
                'expires_at' => $now->copy()->addMinutes(10),
            ])->save();
            $challenge = $active;
        } else {
            $challenge = PhoneLoginChallenge::query()->create([
                'uuid' => (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'phone' => $user->whatsapp_number,
                'verification_method' => 'TOTP',
                'installation_id_hash' => $installationHash,
                'token_hash' => hash('sha256', $token),
                'otp_hash' => null,
                'send_count' => 0,
                'window_started_at' => $now,
                'last_sent_at' => $now,
                'expires_at' => $now->copy()->addMinutes(10),
            ]);
        }

        return [
            'verification_required' => true,
            'device_replacement_required' => true,
            'verification_method' => 'TOTP',
            'challenge_id' => $challenge->uuid,
            'challenge_token' => $token,
            'phone' => $challenge->phone,
            'expires_at' => $challenge->expires_at->toISOString(),
            'attempts_remaining' => 3,
            'next_action' => 'VERIFY_NEW_DEVICE_TOTP',
            'devices' => $this->replaceableDevices($user),
        ];
    }

    private function replaceableDevices(User $user): array
    {
        return $user->devices()
            ->where('device_slot', 'MOBILE')
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->orderByDesc('last_seen_at')
            ->get()
            ->map(fn ($device): array => [
                'uuid' => $device->uuid,
                'device_name' => $device->device_name,
                'device_model' => $device->device_model,
                'app_version' => $device->app_version,
                'registered_at' => $device->registered_at?->toISOString(),
                'last_seen_at' => $device->last_seen_at?->toISOString(),
            ])
            ->values()
            ->all();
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
