<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_globals', function (Blueprint $table) {
            $table->id();
            $table->timestamp('captured_at')->unique();
            $table->decimal('btc_dominance', 8, 4)->nullable();
            $table->decimal('eth_dominance', 8, 4)->nullable();
            $table->decimal('total_market_cap', 24, 2)->nullable();
            $table->decimal('total_volume_24h', 24, 2)->nullable();
            $table->decimal('stablecoin_market_cap', 24, 2)->nullable();
            $table->decimal('altcoin_market_cap', 24, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_globals');
    }
};
