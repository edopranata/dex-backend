<?php

namespace App\Services\Strategies;

use App\Models\MarketGlobal;
use App\Models\Token;
use App\Services\Analysis\Indicators;
use App\Services\MarketData\FearGreedClient;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The market at an entry, kept on every strategy position (state.market) so the 10-week review can split results by it
 * (owner, 29 Nov 2026, docs/EVALUASI_AKUN_SISTEM.md in the shared repo), the same fields as FutureSim and SpotSim:
 * BTC's daily close against its SMA50 and its 4h trend (Bybit Indonesia spot, as the BTC filters), the token's own
 * daily SMA50, 4h trend and daily ATR from its DEX candles, the Fear & Greed index, and the correlation and beta of the
 * token's 1h returns to BTC's over the last 72 hours, and the market as a whole (`global`, CoinMarketCap: BTC dominance
 * and its 7-day change, total market cap, stablecoin share). Auto-follow signals keep their own (analysis BTC relation).
 *
 * The 4h trend is "up" when the 4h close is above the EMA50 and the EMA20 above the EMA50, "down" when both are below,
 * else "flat". Missing data leaves a field out; a failure never stops the entry.
 */
class MarketSnapshot
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    public function __construct(private BybitCloses $bybit, private FearGreedClient $fearGreed) {}

    /**
     * @return array<string, mixed>
     */
    public function take(Token $token, int $now): array
    {
        try {
            $snapshot = [
                'btc' => self::$cache['btc:'.intdiv($now, 3600)] ??= $this->btc($now),
                'asset' => $this->asset($token, $now),
                'fear_greed' => $this->fearGreed->latest()['value'] ?? null,
                'global' => self::$cache['global:'.intdiv($now, 3600)] ??= $this->global($now),
                ...$this->followsBtc($token, $now),
            ];

            return array_filter($snapshot, fn (mixed $value): bool => $value !== null && $value !== []);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * BTC's part and the Fear & Greed index alone, for reports.
     *
     * @return array{btc?: array<string, mixed>, fear_greed?: int, global?: array<string, float>}
     */
    public function market(int $now): array
    {
        try {
            return array_filter([
                'btc' => self::$cache['btc:'.intdiv($now, 3600)] ??= $this->btc($now),
                'fear_greed' => $this->fearGreed->latest()['value'] ?? null,
                'global' => self::$cache['global:'.intdiv($now, 3600)] ??= $this->global($now),
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * The crypto market as a whole at `now` (CoinMarketCap global metrics, at most 3 hours old): BTC and ETH dominance,
     * total market cap in billions of USD, the stablecoins' share of it, BTC dominance's change over 7 days, and
     * CoinMarketCap's daily Fear & Greed and Altcoin Season Index.
     *
     * @return array<string, float>
     */
    public function global(int $now): array
    {
        $at = CarbonImmutable::createFromTimestamp($now, 'UTC');
        $row = MarketGlobal::query()->where('captured_at', '<=', $at)->where('captured_at', '>=', $at->subHours(3))->latest('captured_at')->first();
        if ($row === null) {
            return [];
        }
        $week = MarketGlobal::query()->where('captured_at', '<=', $at->subDays(7))->where('captured_at', '>=', $at->subDays(7)->subHours(3))->latest('captured_at')->first();

        // The daily indexes: the last value of the past 36 hours.
        $daily = fn (string $column): ?int => MarketGlobal::query()->whereNotNull($column)->where('captured_at', '<=', $at)
            ->where('captured_at', '>=', $at->subHours(36))->latest('captured_at')->value($column);

        return array_filter([
            'cmc_fear_greed' => ($v = $daily('cmc_fear_greed')) === null ? null : (float) $v,
            'altcoin_season' => ($v = $daily('altcoin_season')) === null ? null : (float) $v,
            'btc_dominance' => $row->btc_dominance === null ? null : round($row->btc_dominance, 2),
            'eth_dominance' => $row->eth_dominance === null ? null : round($row->eth_dominance, 2),
            'total_market_cap_b' => $row->total_market_cap === null ? null : round($row->total_market_cap / 1e9, 1),
            'stablecoin_share_pct' => $row->total_market_cap > 0 && $row->stablecoin_market_cap !== null ? round($row->stablecoin_market_cap / $row->total_market_cap * 100, 2) : null,
            'btc_dominance_change_7d' => $week?->btc_dominance !== null && $row->btc_dominance !== null ? round($row->btc_dominance - $week->btc_dominance, 2) : null,
        ], fn (?float $value): bool => $value !== null);
    }

    /**
     * @return array{above_sma50?: bool, gap_pct?: float, trend_4h?: string}
     */
    private function btc(int $now): array
    {
        // The same requests as the BTC filters (StrategyContext), so they share the cached answer.
        return [
            ...self::sma50(array_slice($this->bybit->closes('BTCUSDT', '1d', 60, intdiv($now, 86400) * 86400) ?? [], -50)),
            ...self::trend4h(array_slice($this->bybit->closes('BTCUSDT', '4h', 1000, intdiv($now, 14400) * 14400) ?? [], -200)),
        ];
    }

    /**
     * @return array{above_sma50?: bool, gap_pct?: float, trend_4h?: string, atr_pct?: float}
     */
    private function asset(Token $token, int $now): array
    {
        $days = Bars::load($token->id, '1d', 50, $now);
        $out = [...self::sma50($days->c), ...self::trend4h(Bars::load($token->id, '4h', 60, $now)->c)];

        $n = $days->count();
        if ($n >= 15) {
            $atr = Indicators::atr(array_slice($days->h, -15), array_slice($days->l, -15), array_slice($days->c, -15))[14] ?? null;
            if ($atr !== null && $days->c[$n - 1] > 0) {
                $out['atr_pct'] = round($atr / $days->c[$n - 1] * 100, 2);
            }
        }

        return $out;
    }

    /**
     * @param  list<float>  $closes
     * @return array{above_sma50?: bool, gap_pct?: float}
     */
    private static function sma50(array $closes): array
    {
        if (count($closes) < 50) {
            return [];
        }
        $closes = array_slice($closes, -50);
        $sma = array_sum($closes) / 50;

        return $sma > 0 ? ['above_sma50' => end($closes) > $sma, 'gap_pct' => round((end($closes) / $sma - 1) * 100, 2)] : [];
    }

    /**
     * @param  list<float>  $closes  4h closes, oldest first.
     * @return array{trend_4h?: string}
     */
    private static function trend4h(array $closes): array
    {
        $last = count($closes) - 1;
        if ($last < 50) {
            return [];
        }
        $ema20 = Indicators::ema($closes, 20)[$last];
        $ema50 = Indicators::ema($closes, 50)[$last];

        return ['trend_4h' => match (true) {
            $closes[$last] > $ema50 && $ema20 > $ema50 => 'up',
            $closes[$last] < $ema50 && $ema20 < $ema50 => 'down',
            default => 'flat',
        }];
    }

    /**
     * Correlation and beta of the token's 1h returns to BTC's over the last 72 hours (at least 40 shared hours).
     *
     * @return array{corr_btc?: float, beta_btc?: float}
     */
    private function followsBtc(Token $token, int $now): array
    {
        $btcCloses = $this->bybit->closes('BTCUSDT', '1h', 75, $now) ?? [];
        $lastOpen = intdiv($now, 3600) * 3600 - 3600;
        $btc = [];
        foreach (array_reverse($btcCloses) as $back => $close) {
            $btc[$lastOpen - $back * 3600] = $close;
        }
        $bars = Bars::load($token->id, '1h', 73, $now);
        $asset = array_combine($bars->t, $bars->c);

        $x = $y = [];
        foreach ($asset as $t => $close) {
            $previous = $t - 3600;
            if (isset($asset[$previous], $btc[$t], $btc[$previous]) && $asset[$previous] > 0 && $btc[$previous] > 0) {
                $x[] = $btc[$t] / $btc[$previous] - 1;
                $y[] = $close / $asset[$previous] - 1;
            }
        }
        if (count($x) < 40) {
            return [];
        }

        $mx = array_sum($x) / count($x);
        $my = array_sum($y) / count($y);
        $cov = $vx = $vy = 0.0;
        foreach ($x as $i => $xi) {
            $cov += ($xi - $mx) * ($y[$i] - $my);
            $vx += ($xi - $mx) ** 2;
            $vy += ($y[$i] - $my) ** 2;
        }

        return $vx > 0 && $vy > 0 ? ['corr_btc' => round($cov / sqrt($vx * $vy), 2), 'beta_btc' => round($cov / $vx, 2)] : [];
    }
}
