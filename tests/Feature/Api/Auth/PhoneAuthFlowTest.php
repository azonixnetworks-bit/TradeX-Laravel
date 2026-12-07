<?php

namespace Tests\Feature\Api\Auth;

use App\Models\PhoneAuthChallenge;
use App\Models\PhoneLoginChallenge;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\Social\SocialIdentity;
use App\Services\Auth\Social\SocialProviderVerifier;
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
            ->assertJsonMissingPath('data.verification_required')
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

        $this->assertNotEmpty($login->json('data.access_token'));
        $this->assertNotEmpty($login->json('data.refresh_token'));
    }

    public function test_new_google_user_verifies_phone_before_account_creation(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');
        $this->mock(SocialProviderVerifier::class)
            ->shouldReceive('verify')->once()->with('google', 'test-google-credential')
            ->andReturn(new SocialIdentity('google', 'new-subject', 'new@example.test', true, 'New User'));

        $start = $this->postJson('/api/v1/auth/phone/start', [
            'phone' => '+94770000003',
            'country_code' => 'LK',
        ])->assertCreated();

        $credentials = [
            'challenge_id' => $start->json('data.challenge_id'),
            'challenge_token' => $start->json('data.challenge_token'),
        ];
        $challenge = PhoneAuthChallenge::query()->where('uuid', $credentials['challenge_id'])->firstOrFail();
        $challenge->forceFill(['otp_hash' => hash('sha256', '123456')])->save();

        $this->postJson('/api/v1/auth/phone/verify', [
            ...$credentials,
            'otp_code' => '654321',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_MOBILE_OTP');

        $this->postJson('/api/v1/auth/phone/verify', [
            ...$credentials,
            'otp_code' => '123456',
        ])->assertOk()->assertJsonPath('data.next_action', 'ACCEPT_AGREEMENTS');
        $this->assertDatabaseCount('users', 0);

        $this->postJson('/api/v1/auth/phone/complete', [
            ...$credentials,
            'google_credential' => 'test-google-credential',
            'accept_risk' => true,
            'accept_disclaimer' => true,
            'accept_terms' => true,
            'installation_id' => '11111111-2222-4333-8444-555555555555',
            'platform' => 'ANDROID',
        ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

        $user = User::query()->where('email', 'new@example.test')->firstOrFail();
        $this->assertSame('+94770000003', $user->whatsapp_number);
        $this->assertNotNull($user->whatsapp_verified_at);
        $this->assertDatabaseHas('user_social_accounts', [
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_user_id' => 'new-subject',
        ]);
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

    public function test_full_mobile_slots_require_otp_and_allow_selected_device_replacement(): void
    {
        config()->set('tradex_registration.delivery.whatsapp_driver', 'log');
        config()->set('tradex_mobile_security.customer_devices.mobile_active_limit', 2);

        $user = User::factory()->create([
            'password' => 'StrongPass123!',
            'whatsapp_number' => '+94771234567',
            'whatsapp_verified_at' => now(),
            'status' => 'ACTIVE',
        ]);

        $older = $user->devices()->create([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'device_slot' => UserDevice::SLOT_MOBILE,
            'platform' => UserDevice::PLATFORM_ANDROID,
            'device_name' => 'Old phone',
            'device_model' => 'OLD-1',
            'app_version' => '1.0.0+2009',
            'installation_id_hash' => hash('sha256', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            'is_trusted' => true,
            'is_active' => true,
            'registered_at' => now()->subMonth(),
            'last_seen_at' => now()->subWeek(),
        ]);
        $current = $user->devices()->create([
            'uuid' => '22222222-2222-4222-8222-222222222222',
            'device_slot' => UserDevice::SLOT_MOBILE,
            'platform' => UserDevice::PLATFORM_ANDROID,
            'device_name' => 'Current phone',
            'device_model' => 'CURRENT-1',
            'app_version' => '1.0.0+2011',
            'installation_id_hash' => hash('sha256', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            'is_trusted' => true,
            'is_active' => true,
            'registered_at' => now()->subDay(),
            'last_seen_at' => now(),
        ]);

        $newInstallation = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $payload = [
            'phone' => $user->whatsapp_number,
            'password' => 'StrongPass123!',
            'installation_id' => $newInstallation,
            'platform' => UserDevice::PLATFORM_ANDROID,
            'device_name' => 'Replacement phone',
            'device_model' => 'NEW-1',
            'app_version' => '1.0.0+2012',
        ];

        $login = $this->postJson('/api/v1/auth/phone/login', $payload)
            ->assertOk()
            ->assertJsonPath('data.device_replacement_required', true)
            ->assertJsonPath('data.verification_method', 'SMS')
            ->assertJsonCount(2, 'data.devices');

        $challenge = PhoneLoginChallenge::query()
            ->where('uuid', $login->json('data.challenge_id'))
            ->firstOrFail();
        $challenge->forceFill(['otp_hash' => hash('sha256', '123456')])->save();

        $verified = $this->postJson('/api/v1/auth/phone/login/verify', [
            'challenge_id' => $challenge->uuid,
            'challenge_token' => $login->json('data.challenge_token'),
            'otp_code' => '123456',
            'replace_device_uuid' => $older->uuid,
            'installation_id' => $newInstallation,
            'platform' => UserDevice::PLATFORM_ANDROID,
            'device_name' => 'Replacement phone',
            'device_model' => 'NEW-1',
            'app_version' => '1.0.0+2012',
        ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

        $this->assertNotEmpty($verified->json('data.access_token'));
        $this->assertNotNull($older->fresh()->revoked_at);
        $this->assertFalse($older->fresh()->is_active);
        $this->assertTrue($current->fresh()->is_active);
        $this->assertDatabaseHas('user_devices', [
            'user_id' => $user->getKey(),
            'installation_id_hash' => hash('sha256', $newInstallation),
            'is_active' => true,
            'is_trusted' => true,
        ]);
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
}
