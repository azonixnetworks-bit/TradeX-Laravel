<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

class SendProfileSetupOtpEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [15, 60, 180];

    public function __construct(
        public readonly string $email,
        public readonly string $code,
        public readonly string $purpose,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        Mail::raw(
            "Your TradeX OS profile verification code is {$this->code}. "
            .'It expires in 10 minutes. Do not share it with anyone.',
            fn ($message) => $message
                ->to($this->email)
                ->subject('TradeX OS profile verification code')
        );
    }
}
