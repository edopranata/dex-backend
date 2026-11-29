<?php

namespace App\Console\Commands;

use App\Models\MarketGlobal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

#[Signature('app:sync-cmc-indexes')]
#[Description('Fear & Greed dan Altcoin Season Index CoinMarketCap hari ini (2 kredit); hanya bila API key diisi')]
class SyncCmcIndexesCommand extends Command
{
    public function handle(): int
    {
        $key = (string) config('market.cmc.api_key');
        if ($key === '') {
            $this->components->info('API key CoinMarketCap belum diisi; tidak ada yang diambil.');

            return self::SUCCESS;
        }

        $values = [];
        foreach (['cmc_fear_greed' => ['/v3/fear-and-greed/latest', 'value'], 'altcoin_season' => ['/v1/altcoin-season-index/latest', 'altcoin_index']] as $column => [$path, $field]) {
            $response = Http::timeout(20)->retry(2, 2000, throw: false)->withHeaders(['X-CMC_PRO_API_KEY' => $key, 'Accept' => 'application/json'])
                ->get(rtrim((string) config('market.cmc.base_url'), '/').$path);
            $status = $response->json('status') ?? [];
            if (! $response->successful() || (int) ($status['error_code'] ?? 1) !== 0) {
                $this->components->error('CoinMarketCap: '.($status['error_message'] ?? "HTTP {$response->status()}"));

                return self::FAILURE;
            }
            $value = $response->json("data.{$field}");
            if (is_numeric($value)) {
                $values[$column] = (int) round((float) $value);
            }
        }

        if ($values !== []) {
            MarketGlobal::query()->updateOrCreate(['captured_at' => now()->startOfHour()], $values);
        }
        $this->components->info('Fear & Greed CMC '.($values['cmc_fear_greed'] ?? '?').', altseason '.($values['altcoin_season'] ?? '?').'.');

        return self::SUCCESS;
    }
}
