<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserProfileSetupChallenge extends Model
{
    public const EMAIL_ADD = 'EMAIL_ADD';

    public const PASSWORD_SET = 'PASSWORD_SET';

    protected $guarded = [];

    protected $hidden = ['target', 'token_hash', 'otp_hash'];

    protected function casts(): array
    {
        return ['target' => 'encrypted', 'expires_at' => 'datetime', 'consumed_at' => 'datetime', 'invalidated_at' => 'datetime'];
    }
}
