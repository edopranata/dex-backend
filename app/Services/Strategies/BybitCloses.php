<?php

namespace App\Services\Strategies;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Closed spot candles of a major coin from Bybit Indonesia's public API (the source FutureSim, SpotSim and
 * app:market-turn-check read BTC from), for the strategy accounts' BTC and ETH filters: the cbBTC pool has too short a
 * daily history for an SMA50 (38 days on 28 Nov 2026). One request per candle, cached; null when it cannot be read.
 * Bybit global answers when Bybit Indonesia does not (maintenance 5-6 Dec 2026): the same candles, compared 30 Nov 2026.
 */
class BybitCloses
{
    /** Bybit Indonesia first, then Bybit global. */
    private const HOSTS = ['https://api.bybit.id', 'https://api.bybit.com'];

    /** Bybit interval per timeframe. */
    private const INTERVALS = ['1h' => '60', '4h' => '240', '1d' => 'D'];

    /**
     * Closes of the candles that closed by `until` (s), oldest first, or null.
     *
     * @return list<float>|null
     */
    public function closes(string $symbol, string $timeframe, int $limit, int $until): ?array
    {
        $seconds = Bars::SECONDS[$timeframe];
        $key = "strategy-accounts:bybit:{$symbol}:{$timeframe}:{$limit}:".intdiv($until, $seconds);

        $closes = Cache::get($key);
        if (is_array($closes)) {
            return $closes;
        }

        try {
            $list = self::klines(['category' => 'spot', 'symbol' => $symbol, 'interval' => self::INTERVALS[$timeframe], 'limit' => $limit]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $closes = collect($list)->filter(fn (array $k): bool => intdiv((int) $k[0], 1000) + $seconds <= $until)
            ->sortBy(fn (array $k): int => (int) $k[0])->map(fn (array $k): float => (float) $k[4])->values()->all();
        Cache::put($key, $closes, now()->addSeconds($seconds * 2));

        return $closes;
    }

    /**
     * Rows of /v5/market/kline, newest first as Bybit sends them, from the first host that answers with candles. An
     * answer without candles moves on to the next host too (Bybit Indonesia's maintenance, 5-6 Dec 2026, may answer
     * "OK" with an empty list); it is the result only when no host has candles.
     *
     * @param  array<string, int|string>  $query
     * @return list<array<int, string>>
     *
     * @throws Throwable The last host's error when none answers.
     */
    public static function klines(array $query): array
    {
        $error = null;
        $empty = false;

        foreach (self::HOSTS as $host) {
            try {
                $body = Http::timeout(15)->get("{$host}/v5/market/kline", $query)->throw()->json();
                if (! is_array($body) || ($body['retCode'] ?? null) !== 0) {
                    throw new RuntimeException("Bybit {$host}: ".(is_array($body) ? ($body['retMsg'] ?? 'tanpa pesan') : 'bukan JSON'));
                }

                $list = $body['result']['list'] ?? [];
                if ($list !== []) {
                    return $list;
                }
                $empty = true;
            } catch (Throwable $e) {
                $error = $e;
            }
        }

        if ($empty) {
            return [];
        }

        throw $error;
    }
}
