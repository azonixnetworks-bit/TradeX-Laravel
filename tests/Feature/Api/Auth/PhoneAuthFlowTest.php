<?php

namespace Tests\Feature\Api\Auth;

use App\Models\PhoneAuthChallenge;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_mobile_can_create_passwordless_account_accept_agreements_and_receive_session(): void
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
        $this->assertNull($user->password);
        $this->assertNotNull($user->whatsapp_verified_at);
        $this->assertNotNull($challenge->fresh()->agreements_accepted_at);
    }
}
