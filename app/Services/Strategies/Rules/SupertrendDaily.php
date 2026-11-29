<?php

namespace App\Services\Strategies\Rules;

use App\Models\StrategyPosition;
use App\Models\Token;
use App\Services\Strategies\BaseStrategy;
use App\Services\Strategies\StrategyContext;
use App\Services\Strategies\Supertrend;

/**
 * FutureSim's supertrend_1d on DEX tokens (owner, 29 Nov 2026): a BUY at the daily close (00:00 UTC) where the
 * Supertrend (10, 3) of the token's daily candles turns up, sold at the first daily close where it turns down again, at
 * most 60 days. The line is the stop for sizing and R, judged at the daily close only (state.stop_at_close), and trails
 * up every day. Quick test on the DEX daily candles (Aug 2025 - Nov 2026, tokens still liquid, DEX costs): 127 trades,
 * +1.52R per trade, without the best 5 +0.91R, against random entries while the Supertrend points up +0.21R without
 * their best 5; median stop 27%. The EMA200 variant is left out: hardly any token has 200 daily candles.
 */
class SupertrendDaily extends BaseStrategy
{
    public function timeframe(): string
    {
        return '1d';
    }

    public function maxHours(): int
    {
        return 60 * 24;
    }

    public function entry(Token $token, StrategyContext $context): ?array
    {
        $bars = $context->bars($token->id, '1d', 300);
        $last = $bars->count() - 1;
        if ($last < 30 || ! $bars->contiguous(20, 86400) || $bars->t[$last] !== $context->hourEnd - 86400) {
            return null;
        }

        $st = Supertrend::compute($bars);
        if ($st['dir'][$last] !== 1 || $st['dir'][$last - 1] !== -1 || ! $this->filtersPass($context)) {
            return null;
        }

        return [
            'reason' => 'Supertrend (10, 3) harian berbalik naik'.$this->filterNote(),
            'stop' => $st['line'][$last],
            'state' => ['stop_at_close' => true],
        ];
    }

    public function manage(StrategyPosition $position, StrategyContext $context): ?array
    {
        if (! $context->dayClosed()) {
            return null;
        }
        $bars = $context->bars($position->token_id, '1d', 300);
        $last = $bars->count() - 1;
        if ($last < 30 || $position->opened_at->getTimestamp() >= $bars->t[$last] + 86400) {
            return null;  // only daily candles that closed after the entry count
        }

        $st = Supertrend::compute($bars);
        if ($st['dir'][$last] === -1) {
            return ['fraction' => 1.0, 'reason' => 'Close harian di bawah Supertrend'];
        }

        $position->stop = max((float) $position->stop, (float) $st['line'][$last]);

        return null;
    }

    protected function filtersPass(StrategyContext $context): bool
    {
        return true;
    }

    protected function filterNote(): string
    {
        return '';
    }
}
