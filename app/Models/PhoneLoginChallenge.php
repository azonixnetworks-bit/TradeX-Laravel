<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhoneLoginChallenge extends Model
{
    protected $fillable = [
        'uuid', 'user_id', 'phone', 'verification_method', 'installation_id_hash', 'token_hash',
        'otp_hash', 'send_count', 'failed_attempts', 'window_started_at',
        'last_sent_at', 'locked_until', 'expires_at', 'verified_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'window_started_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'locked_until' => 'datetime',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
