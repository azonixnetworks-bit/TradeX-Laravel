<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('coupon_input_visible')->default(false);
            $table->string('checkout_coupon_code', 30)->nullable();
            $table->unsignedInteger('coupon_price_lkr_minor')->nullable();
            $table->unsignedInteger('coupon_usd_rate_lkr_minor')->nullable();
            $table->unsignedInteger('coupon_usdt_rate_lkr_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['coupon_input_visible', 'checkout_coupon_code', 'coupon_price_lkr_minor',
                'coupon_usd_rate_lkr_minor', 'coupon_usdt_rate_lkr_minor']);
        });
    }
};
