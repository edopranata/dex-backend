<?php

namespace App\Console\Commands;

use App\Models\MarketGlobal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

#[Signature('app:sync-global')]
#[Description('Metrik global pasar kripto dari CoinMarketCap (dominasi BTC, total dan stablecoin market cap) untuk jam ini; hanya bila API key diisi')]
class SyncGlobalCommand extends Command
{
    /**
     * Owner, 29 Nov 2026: free Basic plan, REST, 1 credit a call (WebSocket only from the Startup plan).
     */
    public function handle(): int
    {
        $key = (string) config('market.cmc.api_key');
        if ($key === '') {
            $this->components->info('API key CoinMarketCap belum diisi; tidak ada yang diambil.');

            return self::SUCCESS;
        }

        $response = Http::timeout(20)->retry(2, 2000, throw: false)->withHeaders(['X-CMC_PRO_API_KEY' => $key, 'Accept' => 'application/json'])
            ->get(rtrim((string) config('market.cmc.base_url'), '/').'/v1/global-metrics/quotes/latest');
        $status = $response->json('status') ?? [];
        if (! $response->successful() || (int) ($status['error_code'] ?? 1) !== 0) {
            $this->components->error('CoinMarketCap: '.($status['error_message'] ?? "HTTP {$response->status()}"));

            return self::FAILURE;
        }

        $data = $response->json('data') ?? [];
        $usd = $data['quote']['USD'] ?? [];
        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        MarketGlobal::query()->updateOrCreate(['captured_at' => now()->startOfHour()], [
            'btc_dominance' => $number($data['btc_dominance'] ?? null),
            'eth_dominance' => $number($data['eth_dominance'] ?? null),
            'total_market_cap' => $number($usd['total_market_cap'] ?? null),
            'total_volume_24h' => $number($usd['total_volume_24h'] ?? null),
            'stablecoin_market_cap' => $number($usd['stablecoin_market_cap'] ?? null),
            'altcoin_market_cap' => $number($usd['altcoin_market_cap'] ?? null),
        ]);
        $this->components->info('Dominasi BTC '.($data['btc_dominance'] ?? '?').'%.');

        return self::SUCCESS;
    }
}
