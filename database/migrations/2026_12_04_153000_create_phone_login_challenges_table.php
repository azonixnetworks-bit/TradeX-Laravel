<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_login_challenges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('phone', 30);
            $table->string('verification_method', 10)->default('SMS');
            $table->char('installation_id_hash', 64);
            $table->char('token_hash', 64);
            $table->char('otp_hash', 64)->nullable();
            $table->unsignedTinyInteger('send_count')->default(1);
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('window_started_at');
            $table->timestamp('last_sent_at');
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'installation_id_hash'], 'phone_login_device_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_login_challenges');
    }
};
