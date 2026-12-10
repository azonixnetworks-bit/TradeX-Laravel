<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screener_instruments', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 32);
            $table->string('market', 16);
            $table->string('segment', 12)->default('');
            $table->string('region', 32)->default('');
            $table->string('exchange', 16)->default('');
            $table->string('symbol', 64);
            $table->string('name');
            $table->json('metadata');
            $table->boolean('active')->default(true);
            $table->uuid('sync_id');
            $table->timestamps();
            $table->unique(
                ['source', 'market', 'segment', 'region', 'exchange', 'symbol'],
                'screener_instrument_source_identity'
            );
            $table->index(['market', 'segment', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screener_instruments');
    }
};
