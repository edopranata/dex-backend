<?php

namespace App\Services\Strategies\Rules;

use App\Services\Strategies\StrategyContext;

/**
 * SupertrendDaily while BTC's daily close is above its SMA50 (Bybit), as FutureSim's supertrend_1d_btc.
 */
class SupertrendDailyBtc extends SupertrendDaily
{
    protected function filtersPass(StrategyContext $context): bool
    {
        return $context->btcAboveDailySma50();
    }

    protected function filterNote(): string
    {
        return ', BTC di atas SMA50';
    }
}
