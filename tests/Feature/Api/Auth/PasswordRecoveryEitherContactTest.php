<?php

namespace Tests\Feature\Api\Auth;

use App\Models\PasswordRecoverySession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPasswordRecoveryFlow;
use Tests\Concerns\CreatesTradeXMobileSession;
use Tests\TestCase;

class PasswordRecoveryEitherContactTest extends TestCase
{
    use CreatesPasswordRecoveryFlow;
    use CreatesTradeXMobileSession;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePasswordRecoveryTesting();
    }

    public function test_email_recovery_requires_sms_when_verified_mobile_exists(): void
    {
        $user = $this->createApiUser();
        $start = $this->postJson('/api/v1/auth/password-recovery/start', [
            'email' => $user->email,
        ])->assertAccepted()->assertJsonPath('data.next_action', 'VERIFY_EMAIL_OTP');

        $session = PasswordRecoverySession::where('uuid', $start->json('data.recovery_id'))->firstOrFail();
        $this->assertSame($user->getKey(), $session->user_id);
        $this->assertSame('EMAIL', $session->start_channel);

        $base = [
            'recovery_id' => $start->json('data.recovery_id'),
            'recovery_token' => $start->json('data.recovery_token'),
        ];

        $verified = $this->postJson('/api/v1/auth/password-recovery/email/verify', [
            ...$base,
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'VERIFY_WHATSAPP_OTP');

        $this->assertNull($verified->json('data.reset_token'));
        $this->assertNotNull($session->fresh()->email_verified_at);
        $this->assertNull($session->fresh()->whatsapp_verified_at);

        $verified = $this->postJson('/api/v1/auth/password-recovery/whatsapp/verify', [
            ...$base,
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'RESET_PASSWORD');

        $this->assertNotEmpty($verified->json('data.reset_token'));
    }

    public function test_mobile_recovery_requires_email_when_verified_email_exists(): void
    {
        $user = $this->createApiUser();
        $start = $this->postJson('/api/v1/auth/password-recovery/start', [
            'whatsapp_number' => $user->whatsapp_number,
        ])->assertAccepted()->assertJsonPath('data.next_action', 'VERIFY_WHATSAPP_OTP');

        $session = PasswordRecoverySession::where('uuid', $start->json('data.recovery_id'))->firstOrFail();
        $this->assertSame($user->getKey(), $session->user_id);
        $this->assertSame('WHATSAPP', $session->start_channel);

        $base = [
            'recovery_id' => $start->json('data.recovery_id'),
            'recovery_token' => $start->json('data.recovery_token'),
        ];

        $verified = $this->postJson('/api/v1/auth/password-recovery/whatsapp/verify', [
            ...$base,
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'VERIFY_EMAIL_OTP');

        $this->assertNull($verified->json('data.reset_token'));
        $this->assertNotNull($session->fresh()->whatsapp_verified_at);
        $this->assertNull($session->fresh()->email_verified_at);

        $verified = $this->postJson('/api/v1/auth/password-recovery/email/verify', [
            ...$base,
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'RESET_PASSWORD');

        $this->assertNotEmpty($verified->json('data.reset_token'));
    }

    public function test_verified_mobile_can_start_sms_recovery_without_totp_setup(): void
    {
        $user = $this->createApiUser();
        $user->forceFill([
            'email' => null,
            'email_verified_at' => null,
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_last_used_step' => null,
        ])->save();

        $start = $this->postJson('/api/v1/auth/password-recovery/start', [
            'whatsapp_number' => $user->whatsapp_number,
        ])->assertAccepted()->assertJsonPath('data.next_action', 'VERIFY_WHATSAPP_OTP');

        $session = PasswordRecoverySession::where('uuid', $start->json('data.recovery_id'))->firstOrFail();
        $this->assertSame($user->getKey(), $session->user_id);

        $verified = $this->postJson('/api/v1/auth/password-recovery/whatsapp/verify', [
            'recovery_id' => $start->json('data.recovery_id'),
            'recovery_token' => $start->json('data.recovery_token'),
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'RESET_PASSWORD');

        $this->assertNotEmpty($verified->json('data.reset_token'));
    }

    public function test_verified_email_without_mobile_can_reset_after_email_otp(): void
    {
        $user = $this->createApiUser();
        $user->forceFill([
            'whatsapp_number' => null,
            'whatsapp_verified_at' => null,
        ])->save();

        $start = $this->postJson('/api/v1/auth/password-recovery/start', [
            'email' => $user->email,
        ])->assertAccepted()->assertJsonPath('data.next_action', 'VERIFY_EMAIL_OTP');

        $verified = $this->postJson('/api/v1/auth/password-recovery/email/verify', [
            'recovery_id' => $start->json('data.recovery_id'),
            'recovery_token' => $start->json('data.recovery_token'),
            'otp_code' => $this->passwordRecoveryOtp,
        ])->assertOk()->assertJsonPath('data.next_action', 'RESET_PASSWORD');

        $this->assertNotEmpty($verified->json('data.reset_token'));
    }

    public function test_missing_both_contacts_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/password-recovery/start', [])
            ->assertUnprocessable();
    }

    public function test_unknown_whatsapp_returns_a_decoy_with_same_response(): void
    {
        $user = $this->createApiUser();
        $real = $this->postJson('/api/v1/auth/password-recovery/start', [
            'whatsapp_number' => $user->whatsapp_number,
        ])->assertAccepted();
        $fake = $this->postJson('/api/v1/auth/password-recovery/start', [
            'whatsapp_number' => '+94779999999',
        ])->assertAccepted();

        $this->assertSame($real->json('data.next_action'), $fake->json('data.next_action'));
        $this->assertSame($real->json('data.message'), $fake->json('data.message'));
        $this->assertNull(
            PasswordRecoverySession::where('uuid', $fake->json('data.recovery_id'))->firstOrFail()->user_id
        );
    }

    public function test_mismatched_two_contacts_is_still_a_decoy(): void
    {
        $user = $this->createApiUser();
        $start = $this->postJson('/api/v1/auth/password-recovery/start', [
            'email' => $user->email,
            'whatsapp_number' => '+94778888888',
        ])->assertAccepted()->assertJsonPath('data.next_action', 'VERIFY_EMAIL_OTP');

        $this->assertNull(
            PasswordRecoverySession::where('uuid', $start->json('data.recovery_id'))->firstOrFail()->user_id
        );
    }
}
