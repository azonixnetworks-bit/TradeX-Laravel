<?php

namespace Tests\Feature\Api\Profile;

use App\Jobs\SendProfileSetupOtpEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesTradeXMobileSession;
use Tests\TestCase;

class ProfileCompletionTest extends TestCase
{
    use CreatesTradeXMobileSession;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tradex_profile.completion_email_driver', 'log');
        config()->set('tradex_profile.testing.fixed_setup_otp', '123456');
    }

    public function test_profile_name_locks_and_email_and_password_can_be_completed(): void
    {
        $this->assertSame(
            'text',
            Schema::getColumnType('user_profile_setup_challenges', 'target')
        );

        $user = $this->createApiUser([
            'name' => 'TradeX Member 1234',
            'email' => null,
            'email_verified_at' => null,
            'password' => null,
        ]);
        $token = $this->issueBoundToken($user);

        $this->withToken($token)->patchJson('/api/v1/profile/completion', [
            'full_name' => 'Test Customer',
            'confirm_full_name' => true,
            'country_code' => 'LK',
            'date_of_birth' => '1995-05-15',
            'address' => '10 Test Street, Colombo',
        ])->assertOk()->assertJsonPath('data.name_locked', true);

        $this->withToken($token)->patchJson('/api/v1/profile/completion', [
            'full_name' => 'Changed Name',
            'confirm_full_name' => true,
        ])->assertStatus(409)->assertJsonPath('error.code', 'FULL_NAME_LOCKED');

        $email = $this->withToken($token)->postJson('/api/v1/profile/completion/email/request', [
            'email' => 'profile-complete@example.test',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/v1/profile/completion/email/confirm', [
            'challenge_id' => $email->json('data.challenge_id'),
            'challenge_token' => $email->json('data.challenge_token'),
            'otp_code' => '123456',
        ])->assertOk()->assertJsonPath('data.email_verified', true);

        $password = $this->withToken($token)->postJson('/api/v1/profile/completion/password/request')->assertOk();
        $this->withToken($token)->postJson('/api/v1/profile/completion/password/update', [
            'challenge_id' => $password->json('data.challenge_id'),
            'challenge_token' => $password->json('data.challenge_token'),
            'otp_code' => '123456',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertOk()->assertJsonPath('data.has_password', true)->assertJsonPath('data.completion_percent', 100);
    }

    public function test_profile_email_otp_is_queued_without_blocking_the_request(): void
    {
        Queue::fake();
        config()->set('tradex_profile.completion_email_driver', 'mail');

        $user = $this->createApiUser([
            'email' => null,
            'email_verified_at' => null,
        ]);

        $this->withToken($this->issueBoundToken($user))
            ->postJson('/api/v1/profile/completion/email/request', [
                'email' => 'queued-profile@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('data.next_action', 'CONFIRM_EMAIL_OTP');

        Queue::assertPushed(
            SendProfileSetupOtpEmail::class,
            fn (SendProfileSetupOtpEmail $job): bool => $job->email === 'queued-profile@example.test'
                && $job->code === '123456'
                && $job->purpose === 'EMAIL_ADD'
        );
    }
}
