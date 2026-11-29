<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The crypto market as a whole each hour (CoinMarketCap global metrics, owner 29 Nov 2026): BTC and ETH dominance,
 * total market cap and volume, stablecoin and altcoin market cap, in USD; once a day also CoinMarketCap's own Fear &
 * Greed and Altcoin Season Index (0-100).
 */
#[Fillable(['captured_at', 'btc_dominance', 'eth_dominance', 'total_market_cap', 'total_volume_24h', 'stablecoin_market_cap', 'altcoin_market_cap', 'cmc_fear_greed', 'altcoin_season'])]
class MarketGlobal extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'btc_dominance' => 'float',
            'eth_dominance' => 'float',
            'total_market_cap' => 'float',
            'total_volume_24h' => 'float',
            'stablecoin_market_cap' => 'float',
            'altcoin_market_cap' => 'float',
            'cmc_fear_greed' => 'integer',
            'altcoin_season' => 'integer',
        ];
    }
}
