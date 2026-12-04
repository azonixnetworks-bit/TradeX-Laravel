<?php

namespace Tests\Feature\Api\Auth;

use App\Models\PhoneAuthChallenge;
use App\Models\PhoneLoginChallenge;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_mobile_creates_password_account_and_can_login_again_without_sms(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');

        $start = $this->postJson('/api/v1/auth/phone/start', [
            'phone' => '+94771234567',
            'country_code' => 'LK',
        ])->assertCreated()->assertJsonPath('data.next_action', 'VERIFY_MOBILE_OTP');

        $challenge = PhoneAuthChallenge::query()
            ->where('uuid', $start->json('data.challenge_id'))
            ->firstOrFail();
        $challenge->forceFill(['otp_hash' => hash('sha256', '123456')])->save();

        $credentials = [
            'challenge_id' => $challenge->uuid,
            'challenge_token' => $start->json('data.challenge_token'),
        ];

        $this->postJson('/api/v1/auth/phone/verify', [
            ...$credentials,
            'otp_code' => '123456',
        ])->assertOk()->assertJsonPath('data.next_action', 'ACCEPT_AGREEMENTS');

        $complete = $this->postJson('/api/v1/auth/phone/complete', [
            ...$credentials,
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'accept_risk' => true,
            'accept_disclaimer' => true,
            'accept_terms' => true,
            'installation_id' => '11111111-2222-4333-8444-555555555555',
            'platform' => 'ANDROID',
            'device_name' => 'Samsung A12',
            'device_model' => 'SM-A125F',
            'app_version' => '1.0.0+2008',
        ])->assertOk();

        $this->assertNotEmpty($complete->json('data.access_token'));
        $this->assertNotEmpty($complete->json('data.refresh_token'));

        $user = User::query()->where('whatsapp_number', '+94771234567')->firstOrFail();
        $this->assertNull($user->email);
        $this->assertTrue(password_verify('StrongPass123!', $user->password));
        $this->assertNotNull($user->whatsapp_verified_at);
        $this->assertNotNull($challenge->fresh()->agreements_accepted_at);

        $loginPayload = [
            'phone' => '+94771234567',
            'password' => 'StrongPass123!',
            'installation_id' => '11111111-2222-4333-8444-666666666666',
            'platform' => 'ANDROID',
            'device_name' => 'Samsung A12',
        ];
        $login = $this->postJson('/api/v1/auth/phone/login', $loginPayload)
            ->assertOk()
            ->assertJsonPath('data.verification_required', true);

        $loginChallenge = PhoneLoginChallenge::query()
            ->where('uuid', $login->json('data.challenge_id'))
            ->firstOrFail();
        $loginChallenge->forceFill(['otp_hash' => hash('sha256', '654321')])->save();

        $verifiedLogin = $this->postJson('/api/v1/auth/phone/login/verify', [
            ...$loginPayload,
            'challenge_id' => $loginChallenge->uuid,
            'challenge_token' => $login->json('data.challenge_token'),
            'otp_code' => '654321',
        ])->assertOk();

        $this->assertNotEmpty($verifiedLogin->json('data.access_token'));
        $this->assertNotEmpty($verifiedLogin->json('data.refresh_token'));

        $this->postJson('/api/v1/auth/phone/login', $loginPayload)
            ->assertOk()
            ->assertJsonMissingPath('data.verification_required')
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
    }

    public function test_phone_completion_requires_confirmed_password(): void
    {
        $challenge = PhoneAuthChallenge::query()->create([
            'uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'phone' => '+94770000000',
            'country_code' => 'LK',
            'otp_hash' => hash('sha256', '123456'),
            'token_hash' => hash('sha256', str_repeat('t', 64)),
            'expires_at' => now()->addMinutes(10),
            'verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/phone/complete', [
            'challenge_id' => $challenge->uuid,
            'challenge_token' => str_repeat('t', 64),
            'accept_risk' => true,
            'accept_disclaimer' => true,
            'accept_terms' => true,
            'installation_id' => '11111111-2222-4333-8444-555555555555',
            'platform' => 'ANDROID',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);
    }

    public function test_existing_passwordless_mobile_user_can_enrol_password_after_otp(): void
    {
        $user = User::factory()->create([
            'email' => null,
            'password' => null,
            'whatsapp_number' => '+94770000001',
        ]);
        $challenge = PhoneAuthChallenge::query()->create([
            'uuid' => 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff',
            'phone' => $user->whatsapp_number,
            'country_code' => 'LK',
            'otp_hash' => hash('sha256', '123456'),
            'token_hash' => hash('sha256', str_repeat('x', 64)),
            'expires_at' => now()->addMinutes(10),
            'verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/phone/complete', [
            'challenge_id' => $challenge->uuid,
            'challenge_token' => str_repeat('x', 64),
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'accept_risk' => true,
            'accept_disclaimer' => true,
            'accept_terms' => true,
            'installation_id' => '11111111-2222-4333-8444-777777777777',
            'platform' => 'ANDROID',
        ])->assertOk();

        $this->assertTrue(password_verify('StrongPass123!', $user->fresh()->password));
    }

    public function test_three_wrong_new_device_codes_lock_verification_for_36_hours(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');
        $user = User::factory()->create([
            'password' => 'StrongPass123!',
            'whatsapp_number' => '+94770000002',
            'status' => 'ACTIVE',
        ]);
        $payload = [
            'phone' => $user->whatsapp_number,
            'password' => 'StrongPass123!',
            'installation_id' => '11111111-2222-4333-8444-888888888888',
            'platform' => 'ANDROID',
        ];
        $login = $this->postJson('/api/v1/auth/phone/login', $payload)->assertOk();
        $verifyPayload = [
            ...$payload,
            'challenge_id' => $login->json('data.challenge_id'),
            'challenge_token' => $login->json('data.challenge_token'),
            'otp_code' => '000000',
        ];

        $this->postJson('/api/v1/auth/phone/login/verify', $verifyPayload)->assertUnprocessable();
        $this->postJson('/api/v1/auth/phone/login/verify', $verifyPayload)->assertUnprocessable();
        $this->postJson('/api/v1/auth/phone/login/verify', $verifyPayload)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'PHONE_LOGIN_LOCKED');

        $locked = PhoneLoginChallenge::query()->where('uuid', $login->json('data.challenge_id'))->firstOrFail();
        $this->assertTrue($locked->locked_until->between(now()->addHours(35), now()->addHours(37)));
    }

    public function test_new_device_uses_totp_without_sending_sms_when_totp_is_confirmed(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');
        $user = User::factory()->create([
            'password' => 'StrongPass123!',
            'whatsapp_number' => '+94770000003',
            'status' => 'ACTIVE',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'totp_confirmed_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/phone/login', [
            'phone' => $user->whatsapp_number,
            'password' => 'StrongPass123!',
            'installation_id' => '11111111-2222-4333-8444-999999999999',
            'platform' => 'ANDROID',
        ])->assertOk()
            ->assertJsonPath('data.verification_method', 'TOTP')
            ->assertJsonPath('data.next_action', 'VERIFY_NEW_DEVICE_TOTP');

        $this->assertDatabaseHas('phone_login_challenges', [
            'user_id' => $user->getKey(),
            'verification_method' => 'TOTP',
            'send_count' => 0,
        ]);
    }

    public function test_fourth_sms_request_for_same_new_device_is_locked_for_36_hours(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');
        $user = User::factory()->create([
            'password' => 'StrongPass123!',
            'whatsapp_number' => '+94770000004',
            'status' => 'ACTIVE',
        ]);
        $payload = [
            'phone' => $user->whatsapp_number,
            'password' => 'StrongPass123!',
            'installation_id' => '21111111-2222-4333-8444-999999999999',
            'platform' => 'ANDROID',
        ];

        for ($request = 1; $request <= 3; $request++) {
            $this->postJson('/api/v1/auth/phone/login', $payload)->assertOk();
            PhoneLoginChallenge::query()->latest('id')->firstOrFail()
                ->forceFill(['last_sent_at' => now()->subMinutes(2)])->save();
        }

        $this->postJson('/api/v1/auth/phone/login', $payload)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'PHONE_LOGIN_LOCKED');
    }
}
