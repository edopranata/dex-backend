<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Setups a market filter held back (owner, 29 Nov 2026): for the 10-week review of whether following BTC's trend
     * helps, with the plan the strategy would have entered.
     */
    public function up(): void
    {
        Schema::create('blocked_setups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('token_id')->constrained()->cascadeOnDelete();
            $table->decimal('price', 24, 10)->nullable();
            $table->json('reasons');
            $table->json('entry');
            $table->timestamp('blocked_at');

            $table->index(['strategy_account_id', 'blocked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_setups');
    }
};
