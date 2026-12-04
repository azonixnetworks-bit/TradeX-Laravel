<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('security_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('audit_log_id')->nullable()->unique()->constrained('audit_logs')->nullOnDelete();
            $table->string('event_type', 120)->index();
            $table->string('severity', 20)->index();
            $table->string('status', 20)->default('OPEN')->index();
            $table->string('ip_address', 45)->nullable()->index();
            $table->string('summary', 255);
            $table->timestamp('occurred_at')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_incidents');
    }
};
