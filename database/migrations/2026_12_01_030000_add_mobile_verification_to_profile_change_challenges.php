<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profile_change_challenges', function (Blueprint $table): void {
            $table->char('mobile_otp_hmac', 64)->nullable()->after('otp_hmac');
            $table->unsignedSmallInteger('mobile_attempts')->default(0)->after('attempts');
            $table->timestamp('email_verified_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_profile_change_challenges', function (Blueprint $table): void {
            $table->dropColumn(['mobile_otp_hmac', 'mobile_attempts', 'email_verified_at']);
        });
    }
};
