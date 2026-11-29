<?php

namespace App\Services\Strategies;

/**
 * Supertrend as TradingView draws it (period 10, multiplier 3 by default): ATR with Wilder's smoothing, bands at
 * hl2 -+ multiplier x ATR carried over while the close stays on their side, and the trend flipping when the close
 * crosses the band. Same formula as FutureSim and future/review/supertrend/st.py (backtest 29 Nov 2026).
 */
class Supertrend
{
    /**
     * The line and direction (1 up, -1 down, 0 before the ATR exists) per candle.
     *
     * @return array{line: list<float|null>, dir: list<int>}
     */
    public static function compute(Bars $bars, int $period = 10, float $multiplier = 3.0): array
    {
        $n = $bars->count();
        $atr = array_fill(0, $n, null);
        for ($i = 0; $i < $n; $i++) {
            if ($i === $period - 1) {
                $sum = 0.0;
                for ($k = 0; $k < $period; $k++) {
                    $sum += max($bars->h[$k] - $bars->l[$k], 0.0);
                }
                $atr[$i] = $sum / $period;
            } elseif ($i >= $period) {
                $tr = max($bars->h[$i] - $bars->l[$i], abs($bars->h[$i] - $bars->c[$i - 1]), abs($bars->l[$i] - $bars->c[$i - 1]));
                $atr[$i] = ($atr[$i - 1] * ($period - 1) + $tr) / $period;
            }
        }

        $upper = $lower = $line = array_fill(0, $n, null);
        $dir = array_fill(0, $n, 0);
        for ($i = 0; $i < $n; $i++) {
            if ($atr[$i] === null) {
                continue;
            }
            $mid = ($bars->h[$i] + $bars->l[$i]) / 2;
            $low = $mid - $multiplier * $atr[$i];
            $high = $mid + $multiplier * $atr[$i];
            $d = 1;
            if ($lower[$i - 1] ?? null) {
                $close = $bars->c[$i - 1];
                $low = $close > $lower[$i - 1] ? max($low, $lower[$i - 1]) : $low;
                $high = $close < $upper[$i - 1] ? min($high, $upper[$i - 1]) : $high;
                $d = $dir[$i - 1] ?: 1;
                if ($d === -1 && $bars->c[$i] > $upper[$i - 1]) {
                    $d = 1;
                } elseif ($d === 1 && $bars->c[$i] < $lower[$i - 1]) {
                    $d = -1;
                }
            }
            $lower[$i] = $low;
            $upper[$i] = $high;
            $dir[$i] = $d;
            $line[$i] = $d === 1 ? $low : $high;
        }

        return ['line' => $line, 'dir' => $dir];
    }
}
