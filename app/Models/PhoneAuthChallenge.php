<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhoneAuthChallenge extends Model
{
    protected $fillable = [
        'uuid', 'phone', 'country_code', 'otp_hash', 'token_hash',
        'failed_attempts', 'expires_at', 'verified_at',
        'agreements_accepted_at', 'completed_user_id', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'agreements_accepted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
