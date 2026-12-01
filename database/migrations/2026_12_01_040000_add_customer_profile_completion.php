<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('name_confirmed_at')->nullable()->after('name');
            $table->timestamp('country_changed_at')->nullable()->after('country_code');
        });

        Schema::table('user_profiles', function (Blueprint $table): void {
            $table->date('date_of_birth')->nullable()->after('telegram_username');
            $table->text('address')->nullable()->after('date_of_birth');
        });

        Schema::create('user_profile_setup_challenges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 40);
            $table->string('target');
            $table->char('token_hash', 64)->unique();
            $table->char('otp_hash', 64);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'purpose', 'consumed_at'], 'profile_setup_challenge_lookup');
        });

        Schema::create('user_email_recovery_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('requested_email');
            $table->string('status', 24)->default('PENDING');
            $table->string('request_ip', 45)->nullable();
            $table->text('request_user_agent')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_email_recovery_requests');
        Schema::dropIfExists('user_profile_setup_challenges');
        Schema::table('user_profiles', fn (Blueprint $table) => $table->dropColumn(['date_of_birth', 'address']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['name_confirmed_at', 'country_changed_at']));
    }
};
