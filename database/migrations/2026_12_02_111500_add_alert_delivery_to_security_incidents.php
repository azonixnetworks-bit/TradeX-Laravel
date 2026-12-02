<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('security_incidents', function (Blueprint $table): void {
            $table->timestamp('alert_sent_at')->nullable()->index()->after('occurred_at');
            $table->string('alert_error', 255)->nullable()->after('alert_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('security_incidents', function (Blueprint $table): void {
            $table->dropColumn(['alert_sent_at', 'alert_error']);
        });
    }
};
