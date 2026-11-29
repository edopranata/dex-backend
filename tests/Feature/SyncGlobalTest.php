<?php

use App\Models\MarketGlobal;
use App\Services\Strategies\MarketSnapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('CoinMarketCap global metrics are stored each hour with the key, and not asked without it', function () {
    Http::fake(['pro-api.coinmarketcap.com/*' => Http::response(['status' => ['error_code' => 0, 'error_message' => null], 'data' => [
        'btc_dominance' => 58.4321, 'eth_dominance' => 11.2,
        'quote' => ['USD' => ['total_market_cap' => 3.1e12, 'total_volume_24h' => 1.2e11, 'stablecoin_market_cap' => 2.9e11, 'altcoin_market_cap' => 1.29e12]],
    ]])]);

    config(['market.cmc.api_key' => '']);
    $this->artisan('app:sync-global')->assertSuccessful();
    Http::assertNothingSent();

    config(['market.cmc.api_key' => 'kunci-uji']);
    $this->artisan('app:sync-global')->assertSuccessful();

    expect(MarketGlobal::query()->sole())->btc_dominance->toEqual(58.4321)
        ->and(app(MarketSnapshot::class)->global(now()->getTimestamp()))->toMatchArray(['btc_dominance' => 58.43, 'total_market_cap_b' => 3100.0, 'stablecoin_share_pct' => 9.35]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-CMC_PRO_API_KEY', 'kunci-uji'));
});

test('a refused key is reported without storing anything', function () {
    Http::fake(['pro-api.coinmarketcap.com/*' => Http::response(['status' => ['error_code' => 1001, 'error_message' => 'This API Key is invalid.']], 401)]);
    config(['market.cmc.api_key' => 'salah']);

    $this->artisan('app:sync-global')->expectsOutputToContain('This API Key is invalid.')->assertFailed();

    expect(MarketGlobal::query()->exists())->toBeFalse();
});

test("CoinMarketCap's daily Fear & Greed and Altcoin Season Index join the hour's global metrics", function () {
    $ok = ['error_code' => 0, 'error_message' => null];
    Http::fake([
        'pro-api.coinmarketcap.com/v1/global-metrics/*' => Http::response(['status' => $ok, 'data' => ['btc_dominance' => 58.6, 'quote' => ['USD' => ['total_market_cap' => 2e12]]]]),
        'pro-api.coinmarketcap.com/v3/fear-and-greed/*' => Http::response(['status' => $ok, 'data' => ['value' => 21, 'value_classification' => 'Extreme fear']]),
        'pro-api.coinmarketcap.com/v1/altcoin-season-index/*' => Http::response(['status' => $ok, 'data' => ['altcoin_index' => 27.4]]),
    ]);
    config(['market.cmc.api_key' => 'kunci-uji']);

    $this->artisan('app:sync-global')->assertSuccessful();
    $this->artisan('app:sync-cmc-indexes')->assertSuccessful();

    expect(MarketGlobal::query()->sole())->cmc_fear_greed->toBe(21)->altcoin_season->toBe(27)
        ->and(app(MarketSnapshot::class)->global(now()->getTimestamp()))->toMatchArray(['cmc_fear_greed' => 21.0, 'altcoin_season' => 27.0, 'btc_dominance' => 58.6]);
});
