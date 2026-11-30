<?php

namespace Tests\Unit\Messaging;

use App\Exceptions\AuthApiException;
use App\Services\Messaging\TextLkSmsGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TextLkSmsGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.textlk.endpoint' => 'https://app.text.lk/api/v3',
            'services.textlk.token' => 'test-token',
            'services.textlk.sender_id' => 'TradeX',
        ]);
    }

    public function test_it_sends_sms_with_bearer_auth_and_normalized_number(): void
    {
        Http::fake([
            'https://app.text.lk/api/v3/sms/send' => Http::response([
                'status' => true,
                'message' => 'SMS queued successfully',
            ]),
        ]);

        app(TextLkSmsGateway::class)->send('+94 77 123 4567', 'OTP 123456');

        Http::assertSent(fn (Request $request): bool =>
            $request->url() === 'https://app.text.lk/api/v3/sms/send'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['recipient'] === '94771234567'
            && $request['sender_id'] === 'TradeX'
            && $request['type'] === 'plain'
            && $request['message'] === 'OTP 123456'
        );
    }

    public function test_provider_failure_is_mapped_to_a_safe_error(): void
    {
        Http::fake([
            '*' => Http::response(['status' => false, 'message' => 'secret detail'], 400),
        ]);

        try {
            app(TextLkSmsGateway::class)->send('+94771234567', 'OTP 123456');
            $this->fail('Expected Text.lk delivery failure.');
        } catch (AuthApiException $exception) {
            $this->assertSame('TEXTLK_SMS_DELIVERY_FAILED', $exception->apiCode);
            $this->assertStringNotContainsString('secret detail', $exception->getMessage());
        }
    }
}
