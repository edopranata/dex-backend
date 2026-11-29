<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_globals', function (Blueprint $table) {
            $table->unsignedTinyInteger('cmc_fear_greed')->nullable();
            $table->unsignedTinyInteger('altcoin_season')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('market_globals', function (Blueprint $table) {
            $table->dropColumn(['cmc_fear_greed', 'altcoin_season']);
        });
    }
};
