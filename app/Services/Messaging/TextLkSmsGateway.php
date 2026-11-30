<?php

namespace App\Services\Messaging;

use App\Exceptions\AuthApiException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class TextLkSmsGateway
{
    public function send(string $phoneNumber, string $message): void
    {
        $token = trim((string) config('services.textlk.token'));
        $senderId = trim((string) config('services.textlk.sender_id'));
        $endpoint = rtrim(
            (string) config('services.textlk.endpoint', 'https://app.text.lk/api/v3'),
            '/'
        );
        $recipient = preg_replace('/\D+/', '', $phoneNumber) ?? '';

        if ($token === '' || $senderId === '' || $recipient === '') {
            throw new AuthApiException(
                503,
                'TEXTLK_SMS_NOT_CONFIGURED',
                'SMS verification provider is not configured.'
            );
        }

        try {
            // Deliberately no automatic retry: a lost provider response may
            // still represent an accepted OTP and must not cause duplicates.
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->connectTimeout((int) config('services.textlk.connect_timeout', 5))
                ->timeout((int) config('services.textlk.timeout', 10))
                ->post($endpoint.'/sms/send', [
                    'recipient' => $recipient,
                    'sender_id' => $senderId,
                    'type' => 'plain',
                    'message' => $message,
                ]);

            $status = $response->json('status');
            $accepted = $status === true || strtolower((string) $status) === 'success';

            if ($response->failed() || ! $accepted) {
                throw new AuthApiException(
                    503,
                    'TEXTLK_SMS_DELIVERY_FAILED',
                    'SMS verification code could not be delivered.'
                );
            }
        } catch (AuthApiException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AuthApiException(
                503,
                'TEXTLK_SMS_DELIVERY_FAILED',
                'SMS verification code could not be delivered.'
            );
        }
    }
}
