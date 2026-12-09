<?php

namespace Tests\Feature\Api\Auth;

use App\Services\Auth\EmailAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailSignupOtpDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_sends_a_six_digit_code_that_can_be_verified(): void
    {
        config([
            'mail.default' => 'array',
            'tradex_registration.delivery.email_driver' => 'mail',
        ]);

        $service = app(EmailAuthService::class);
        $challenge = $service->start('New User', 'new-user@example.test', 'SamplePass1!');
        $this->assertSame('VERIFY_EMAIL_OTP', $challenge['next_action']);

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $html = $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertSame(1, preg_match('/>\s*(\d{6})\s*<\/td>/', $html, $match));

        $verified = $service->verify($challenge['challenge_id'], $challenge['challenge_token'], $match[1]);
        $this->assertSame('ACCEPT_AGREEMENTS', $verified['next_action']);
    }
}
