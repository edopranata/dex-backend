<?php

use App\Models\BlockedSetup;
use App\Models\Candle;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\StrategySnapshot;
use App\Models\Token;
use App\Models\User;
use App\Services\Admin\SettingsStore;
use App\Services\MarketData\BenchmarkTokens;
use App\Services\Strategies\BaseStrategy;
use App\Services\Strategies\Rules\MartingaleAtr;
use App\Services\Strategies\Rules\MartingaleLong;
use App\Services\Strategies\Rules\SupertrendDaily;
use App\Services\Strategies\Rules\TrendLong;
use App\Services\Strategies\StrategyContext;
use App\Services\Strategies\StrategyRunner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A rule that enters with whatever the test sets.
 */
class StubStrategy extends BaseStrategy
{
    /** @var array<string, mixed>|null */
    public static ?array $entry = null;

    public function maxHours(): int
    {
        return 0;
    }

    public function entry(Token $token, StrategyContext $context): ?array
    {
        return static::$entry;
    }
}

/**
 * A rule that enters only while BTC is above its daily SMA50, as the BTC-filtered rules do.
 */
class BtcFilteredStub extends StubStrategy
{
    public function entry(Token $token, StrategyContext $context): ?array
    {
        return $context->btcAboveDailySma50() ? static::$entry : null;
    }
}

beforeEach(function () {
    // 08:10 UTC: the 07:00 hour and the 04:00 4h candle have closed.
    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:10:00', 'UTC'));
    config([
        'market.simulator.fee_rate' => 0.003,
        'market.autofollow.gas_usd.solana' => 0.01,
        'market.strategy_accounts.strategies' => ['stub' => ['class' => StubStrategy::class, 'label' => 'Uji', 'kind' => 'experiment']],
    ]);
    StubStrategy::$entry = null;
    $this->token = Token::factory()->create(['price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 10_000_000]);
    hourCandles($this->token);
});

/**
 * The 1h candle of 07:00 and the 4h candle of 04:00, so the token is ready for the 08:00 decision.
 */
function hourCandles(Token $token): void
{
    Candle::factory()->for($token)->create(['timeframe' => '1h', 'open_time' => CarbonImmutable::parse('2026-11-28 07:00', 'UTC')->timestamp]);
    Candle::factory()->for($token)->create(['timeframe' => '4h', 'open_time' => CarbonImmutable::parse('2026-11-28 04:00', 'UTC')->timestamp]);
}

function quarter(Token $token, string $openTime, float $open, float $high, float $low, float $close): void
{
    Candle::factory()->for($token)->create(['timeframe' => '15m', 'open_time' => CarbonImmutable::parse($openTime, 'UTC')->timestamp,
        'open' => $open, 'high' => $high, 'low' => $low, 'close' => $close]);
}

test('an entry with a stop loses about half a percent of equity at the stop, costs included', function () {
    StubStrategy::$entry = ['reason' => 'uji', 'stop' => 0.95];

    expect(app(StrategyRunner::class)->run())->toMatchArray(['entries' => 1, 'decided' => 1]);

    $position = StrategyPosition::query()->sole();
    $account = StrategyAccount::query()->sole();
    expect($position->status)->toBe('open')
        ->and($position->entry_price)->toEqual(1.0)
        ->and($position->state['initial_risk'])->toEqualWithDelta($position->quantity * 0.05, 1e-6)
        ->and($account->cash)->toEqualWithDelta(10_000 - $position->cost_basis, 1e-6);

    // The 08:15 candle opens at 0.99 and trades through the stop. It is judged one cycle after it closed (audit 2 Dec
    // 2026: the first fetch of a candle can still miss late trades), so not at 08:38 but at 08:53.
    quarter($this->token, '2026-11-28 08:15', 0.99, 0.995, 0.94, 0.945);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:38:00', 'UTC'));
    app(StrategyRunner::class)->run();
    expect($position->refresh()->status)->toBe('open');

    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:53:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $position->refresh();
    expect($position->status)->toBe('closed')
        ->and($position->exit_reason)->toBe('Stop')
        ->and($position->net_pnl)->toEqualWithDelta(-50, 1.0)
        ->and($position->net_pnl / $position->state['initial_risk'])->toBeLessThan(-1.0)->toBeGreaterThan(-1.15)
        ->and(StrategyAccount::query()->sole()->cash)->toEqualWithDelta(10_000 + $position->net_pnl, 1e-6);
});

test('a target at twice the risk is sold at the target', function () {
    StubStrategy::$entry = ['reason' => 'uji', 'stop' => 0.95, 'take_profit_r' => 2.0];
    app(StrategyRunner::class)->run();

    quarter($this->token, '2026-11-28 08:15', 1.0, 1.02, 0.99, 1.01);
    quarter($this->token, '2026-11-28 08:30', 1.01, 1.12, 1.0, 1.11);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:08:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $position = StrategyPosition::query()->sole();
    expect($position->status)->toBe('closed')
        ->and($position->exit_reason)->toBe('Target')
        ->and($position->net_pnl / $position->state['initial_risk'])->toBeGreaterThan(1.85)->toBeLessThan(2.0);
});

test('a token is decided once per closed hour, and only once its candle of that hour is stored', function () {
    StubStrategy::$entry = null;
    $late = Token::factory()->create();
    $runner = app(StrategyRunner::class);

    expect($runner->run()['decided'])->toBe(1)
        ->and($runner->run()['decided'])->toBe(0);

    // The late token's candles arrive within the hour: it is decided on the next run.
    hourCandles($late);
    expect($runner->run()['decided'])->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:08:00', 'UTC'));
    expect($runner->run()['decided'])->toBe(0);  // no 08:00 candles yet
});

test('a limit entry waits, fills at the limit, and an unfilled one expires or is dropped once the target trades', function () {
    $plan = ['reason' => 'uji', 'limit' => 0.98, 'stop' => 0.9, 'take_profit' => 1.2, 'cancel_price' => 1.2];
    StubStrategy::$entry = $plan + ['expires_at' => CarbonImmutable::parse('2026-11-28 09:00', 'UTC')->timestamp];
    app(StrategyRunner::class)->run();
    $filled = StrategyPosition::query()->sole();
    expect($filled->status)->toBe('pending');

    quarter($this->token, '2026-11-28 08:15', 1.0, 1.01, 0.99, 1.0);
    quarter($this->token, '2026-11-28 08:30', 0.985, 0.99, 0.97, 0.975);
    quarter($this->token, '2026-11-28 08:45', 0.98, 1.21, 0.975, 1.2);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:23:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $filled->refresh();
    expect($filled->status)->toBe('closed')
        ->and($filled->entry_price)->toEqual(0.98)
        ->and($filled->exit_reason)->toBe('Target')
        ->and($filled->state['initial_risk'])->toEqualWithDelta($filled->quantity * 0.08, 1e-6);

    // On other tokens: one that never comes down to the limit, and one whose target trades first.
    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:10:00', 'UTC'));
    [$never, $runaway] = [Token::factory()->create(), Token::factory()->create()];
    hourCandles($never);
    hourCandles($runaway);
    app(StrategyRunner::class)->run();
    quarter($never, '2026-11-28 08:15', 1.0, 1.01, 0.99, 1.0);
    quarter($never, '2026-11-28 09:00', 1.0, 1.01, 0.99, 1.0);
    quarter($runaway, '2026-11-28 08:15', 1.0, 1.25, 0.99, 1.2);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:38:00', 'UTC'));
    app(StrategyRunner::class)->run();

    expect(StrategyPosition::query()->where('token_id', $never->id)->sole()->exit_reason)->toBe('Order limit kedaluwarsa')
        ->and(StrategyPosition::query()->where('token_id', $runaway->id)->sole()->exit_reason)->toBe('Target tersentuh sebelum order limit terisi');
});

test('a martingale round adds 1.5 times more 2% lower and sells everything 1.5% above the average', function () {
    config([
        'market.strategy_accounts.strategies' => ['martingale_long' => ['class' => MartingaleLong::class, 'label' => 'Martingale', 'kind' => 'experiment']],
        'market.strategy_accounts.martingale' => ['tokens' => 1, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015],
    ]);
    app(StrategyRunner::class)->run();
    $position = StrategyPosition::query()->sole();
    $unit = $position->quantity * $position->entry_price;
    // 10,000 / (1 + 1.5 + ... + 1.5^8 = 74.887).
    expect($unit)->toEqualWithDelta(10_000 / 74.887, 0.01)->and($position->take_profit)->toEqualWithDelta(1.015, 1e-9);

    // Down to 0.975: the first add at 0.98, 1.5 units; the target moves to 1.5% over the new average.
    quarter($this->token, '2026-11-28 08:15', 0.99, 0.99, 0.975, 0.976);
    quarter($this->token, '2026-11-28 08:30', 0.976, 1.01, 0.976, 1.005);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:08:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $position->refresh();
    $average = ($unit + 1.5 * $unit) / ($unit / 1.0 + 1.5 * $unit / 0.98);
    expect($position->state['adds_done'])->toBe(1)
        ->and($position->entry_price)->toEqualWithDelta($average, 1e-9)
        ->and($position->status)->toBe('closed')
        ->and($position->exit_reason)->toBe('Target')
        ->and($position->gross_pnl)->toBeGreaterThan(0);
});

test('a round that closes and another that adds in the same run both reach the cash', function () {
    config([
        'market.strategy_accounts.strategies' => ['martingale_long' => ['class' => MartingaleLong::class, 'label' => 'Martingale', 'kind' => 'experiment']],
        'market.strategy_accounts.martingale' => ['tokens' => 2, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015, 'exclude_chains' => []],
    ]);
    $falling = Token::factory()->create(['chain_id' => 'solana', 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 5_000_000]);
    hourCandles($falling);
    app(StrategyRunner::class)->run();
    expect(StrategyPosition::query()->count())->toBe(2);

    // One round reaches its target while the other adds at 0.98, in the same run.
    quarter($this->token, '2026-11-28 08:15', 1.0, 1.02, 1.0, 1.016);
    quarter($falling, '2026-11-28 08:15', 0.99, 0.99, 0.975, 0.976);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:53:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $account = StrategyAccount::query()->sole();
    $positions = StrategyPosition::query()->get();
    expect($positions->firstWhere('token_id', $this->token->id)->status)->toBe('closed')
        ->and($positions->firstWhere('token_id', $falling->id)->state['adds_done'])->toBe(1)
        ->and($account->cash)->toEqualWithDelta(
            10_000 - $positions->where('status', 'open')->sum('cost_basis') + $positions->where('status', 'closed')->sum('net_pnl'), 1e-6);
});

test('a token taken off the Market starts no new position, however liquid', function () {
    config([
        'market.strategy_accounts.strategies' => ['martingale_long' => ['class' => MartingaleLong::class, 'label' => 'Martingale', 'kind' => 'experiment']],
        'market.strategy_accounts.martingale' => ['tokens' => 2, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015, 'exclude_chains' => []],
    ]);
    $removed = Token::factory()->create(['chain_id' => 'solana', 'is_active' => false, 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 90_000_000]);
    hourCandles($removed);

    app(StrategyRunner::class)->run();

    expect(StrategyPosition::query()->pluck('token_id')->all())->toBe([$this->token->id]);
});

/**
 * Fifteen daily candles closed before the 08:00 decision of 28 Nov, each `range` wide around 1.0 (a daily ATR of `range`).
 */
function dailyCandles(Token $token, float $range): void
{
    foreach (range(15, 1) as $back) {
        Candle::factory()->for($token)->create(['timeframe' => '1d', 'open_time' => CarbonImmutable::parse('2026-11-28', 'UTC')->subDays($back)->timestamp,
            'open' => 1.0, 'high' => 1 + $range / 2, 'low' => 1 - $range / 2, 'close' => 1.0]);
    }
}

/**
 * The shadow martingale_atr10 alone, with a calm token next to the setup's token (no daily candles) and a wild one.
 */
function atrShadow(): Token
{
    config([
        'market.strategy_accounts.strategies' => ['martingale_atr10' => ['class' => MartingaleAtr::class, 'label' => 'Martingale ATR', 'kind' => 'shadow']],
        'market.strategy_accounts.martingale' => ['tokens' => 2, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015, 'exclude_chains' => []],
        'market.strategy_accounts.martingale_atr' => ['max_atr_pct' => 10.0, 'stop_pct' => 0.25],
    ]);
    $calm = Token::factory()->create(['chain_id' => 'solana', 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 2_000_000]);
    $wild = Token::factory()->create(['chain_id' => 'solana', 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 9_000_000]);
    dailyCandles($calm, 0.06);
    dailyCandles($wild, 0.30);
    hourCandles($calm);
    hourCandles($wild);

    return $calm;
}

test('the ATR martingale shadow starts rounds only on tokens with a daily ATR of at most 10%, at the martingale size, with a stop 25% down', function () {
    $calm = atrShadow();

    app(StrategyRunner::class)->run();

    $position = StrategyPosition::query()->sole();
    expect($position->token_id)->toBe($calm->id)
        ->and($position->stop)->toEqualWithDelta(0.75, 1e-9)
        ->and($position->take_profit)->toEqualWithDelta(1.015, 1e-9)
        // The round's first order, as martingale_long's: equity / tokens / 74.887, not sized from the stop.
        ->and($position->quantity * $position->entry_price)->toEqualWithDelta(10_000 / 2 / 74.887, 0.01)
        // Its stop limits the whole round: no R per trade.
        ->and($position->state)->not->toHaveKey('initial_risk');
});

test('a candle through the ATR martingale\'s stop fills the add levels above it first, then sells the round at the stop', function () {
    $calm = atrShadow();
    app(StrategyRunner::class)->run();
    $position = StrategyPosition::query()->sole();

    quarter($calm, '2026-11-28 08:15', 0.99, 0.99, 0.70, 0.72);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 08:53:00', 'UTC'));
    app(StrategyRunner::class)->run();

    $position->refresh();
    $unit = 10_000 / 2 / ((1.5 ** 9 - 1) / 0.5);
    $quantity = collect(range(0, 8))->sum(fn (int $k): float => $unit * 1.5 ** $k / ($k === 0 ? 1.0 : 1 - 0.02 * $k));
    expect($position->state['adds_done'])->toBe(8)
        ->and($position->quantity)->toEqualWithDelta($quantity, 1e-6)
        ->and($position->status)->toBe('closed')
        ->and($position->exit_reason)->toBe('Stop')
        ->and(collect($position->state['sales'])->last()['price'])->toEqualWithDelta(0.75, 1e-9)
        ->and($position->net_pnl)->toBeLessThan(-0.13 * 5_000)
        ->and(StrategyAccount::query()->sole()->cash)->toEqualWithDelta(10_000 + $position->net_pnl, 1e-6);
});

test('martingale rounds skip Ethereum tokens, and the next most liquid token takes the slot', function () {
    config([
        'market.strategy_accounts.strategies' => ['martingale_long' => ['class' => MartingaleLong::class, 'label' => 'Martingale', 'kind' => 'experiment']],
        'market.strategy_accounts.martingale' => ['tokens' => 2, 'step_pct' => 0.02, 'multiplier' => 1.5, 'adds' => 8, 'take_profit_pct' => 0.015, 'exclude_chains' => ['ethereum']],
    ]);
    $ethereum = Token::factory()->create(['chain_id' => 'ethereum', 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 50_000_000]);
    $base = Token::factory()->create(['chain_id' => 'base', 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 1_000_000]);
    hourCandles($ethereum);
    hourCandles($base);

    app(StrategyRunner::class)->run();

    expect(StrategyPosition::query()->pluck('token_id')->sort()->values()->all())->toBe(collect([$this->token->id, $base->id])->sort()->values()->all());
});

test('a coin traded in two pools is entered once, in its most liquid pool', function () {
    StubStrategy::$entry = ['reason' => 'uji', 'stop' => 0.9];
    $address = '0xAcfE6019Ed1A7Dc6f7B508C02d1b04ec88cC21bf';
    $deep = Token::factory()->create(['chain_id' => 'base', 'token_address' => $address, 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 7_000_000]);
    $shallow = Token::factory()->create(['chain_id' => 'base', 'token_address' => strtolower($address), 'price_usd' => 1.0, 'price_updated_at' => now(), 'liquidity_usd' => 2_800_000]);
    hourCandles($deep);
    hourCandles($shallow);

    app(StrategyRunner::class)->run();

    expect(StrategyPosition::query()->whereIn('token_id', [$deep->id, $shallow->id])->pluck('token_id')->all())->toBe([$deep->id]);

    // A position already held in the other pool blocks the coin too, even when that pool becomes the deeper one.
    StrategyPosition::query()->where('token_id', $deep->id)->update(['token_id' => $shallow->id]);
    $shallow->update(['liquidity_usd' => 9_000_000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:10:00', 'UTC'));
    foreach ([$deep, $shallow] as $pool) {
        Candle::factory()->for($pool)->create(['timeframe' => '1h', 'open_time' => CarbonImmutable::parse('2026-11-28 08:00', 'UTC')->timestamp]);
    }
    app(StrategyRunner::class)->run();

    expect(StrategyPosition::query()->whereIn('token_id', [$deep->id, $shallow->id])->count())->toBe(1);
});

/**
 * Bybit spot daily klines of BTCUSDT (newest first, as the API returns them): 50 days up to `lastDay` closing at
 * `closes`, plus the day still running.
 *
 * @param  list<float>  $closes  Oldest first.
 */
function bybitDays(CarbonImmutable $lastDay, array $closes): array
{
    $list = [[(string) ($lastDay->addDay()->timestamp * 1000), '0', '0', '0', '1', '0', '0']];
    foreach (array_reverse($closes) as $back => $close) {
        $list[] = [(string) ($lastDay->subDays($back)->timestamp * 1000), '0', '0', '0', (string) $close, '0', '0'];
    }

    return ['retCode' => 0, 'result' => ['list' => $list]];
}

test('the trend account holds cbBTC while BTC closes above its SMA50 and sells when it falls below', function () {
    $btc = Token::factory()->create(['chain_id' => 'base', 'pair_address' => config('market.benchmarks.BTC.pair_address'), 'symbol' => 'cbBTC', 'liquidity_usd' => 0]);
    config(['market.strategy_accounts.strategies' => ['btc_trend' => ['class' => TrendLong::class, 'label' => 'Tren', 'kind' => 'shadow']]]);
    $day = CarbonImmutable::parse('2026-11-29 00:00', 'UTC');
    $rising = array_map(fn (int $k): float => 90_000 + 500 * $k, range(0, 49));
    // Daily klines in turn; the 4h and 1h ones the market snapshot asks for are left empty.
    $daily = [bybitDays($day->subDay(), $rising), bybitDays($day, [...array_slice($rising, 1), 50_000.0])];
    Http::fake(['api.bybit.id/*' => function (Request $request) use (&$daily) {
        return Http::response(($request->data()['interval'] ?? null) === 'D' ? array_shift($daily) : ['retCode' => 0, 'result' => ['list' => []]]);
    }]);
    // The token's own candles: the day it is decided on, and its last 15m close as the price.
    Candle::factory()->for($btc)->create(['timeframe' => '1d', 'open_time' => $day->subDay()->timestamp]);
    Candle::factory()->for($btc)->create(['timeframe' => '1h', 'open_time' => $day->subHour()->timestamp]);
    quarter($btc, '2026-11-28 23:45', 114_000, 114_500, 113_800, 114_400);

    // 23:10 is not a day close: nothing is decided.
    $this->travelTo($day->subMinutes(50));
    expect(app(StrategyRunner::class)->run()['entries'])->toBe(0);

    $this->travelTo($day->addMinutes(10));
    expect(app(StrategyRunner::class)->run()['entries'])->toBe(1);
    $position = StrategyPosition::query()->sole();
    expect($position->token_id)->toBe($btc->id)
        ->and($position->stop)->toBeNull()
        ->and($position->entry_price)->toEqual(114_400.0)
        ->and($position->quantity * $position->entry_price)->toEqualWithDelta(1000, 1e-6);  // a tenth of equity, without a stop

    // The next day BTC closes far below its SMA50.
    Candle::factory()->for($btc)->create(['timeframe' => '1d', 'open_time' => $day->timestamp]);
    Candle::factory()->for($btc)->create(['timeframe' => '1h', 'open_time' => $day->addDay()->subHour()->timestamp]);
    $this->travelTo($day->addDay()->addMinutes(10));
    app(StrategyRunner::class)->run();

    expect($position->refresh()->status)->toBe('closed')
        ->and($position->exit_reason)->toBe('BTC turun ke bawah SMA50')
        ->and($position->state['market']['btc'])->toMatchArray(['above_sma50' => true]);
    // One daily request per day, shared by the filter and the market snapshot.
    expect(Http::recorded(fn (Request $request): bool => ($request->data()['interval'] ?? null) === 'D'))->toHaveCount(2);
});

test('strategy accounts appear in the selection with their start and profit, the benchmark left out', function () {
    app(SettingsStore::class)->set(['market.selection.min_trades' => 2]);
    // Net +25 on 10,000: +0.25% realized. Open: 1,000 tokens bought at 1.2, now 1.0: -200, -2% running.
    $account = StrategyAccount::factory()->create(['key' => 'willy', 'started_at' => '2026-11-28 18:00:00', 'cash' => 10_025 - 1200]);
    StrategyAccount::factory()->create(['key' => 'hold_btc', 'kind' => 'benchmark']);
    foreach ([75.0, -50.0] as $net) {
        StrategyPosition::query()->create(['strategy_account_id' => $account->id, 'token_id' => $this->token->id, 'status' => 'closed', 'quantity' => 1000,
            'remaining' => 0, 'entry_price' => 1, 'cost_basis' => 1000, 'stop' => 0.95, 'state' => ['initial_risk' => 50], 'entry_reason' => 'uji',
            'opened_at' => now(), 'checked_until' => 0, 'closed_at' => now(), 'net_pnl' => $net]);
    }
    StrategyPosition::query()->create(['strategy_account_id' => $account->id, 'token_id' => $this->token->id, 'status' => 'open', 'quantity' => 1000,
        'remaining' => 1000, 'entry_price' => 1.2, 'cost_basis' => 1200, 'state' => [], 'entry_reason' => 'uji', 'opened_at' => now(), 'checked_until' => 0]);
    StrategySnapshot::query()->create(['strategy_account_id' => $account->id, 'equity' => 10_000, 'cash' => 10_000, 'taken_at' => now()]);

    $response = $this->actingAs(User::factory()->create())->getJson('/api/reports/selection')->assertOk();
    $rows = collect($response->json('strategy_accounts'))->keyBy('key');

    expect($rows->keys()->all())->toBe(['willy'])
        ->and($rows['willy'])->toMatchArray(['status' => 'active', 'closed' => 2, 'wins' => 1, 'losses' => 1, 'win_rate' => 50, 'avg_r' => 0.25, 'avg_pct' => 1.25, 'return_pct' => 0.25])
        ->and($rows['willy']['started_at'])->toStartWith('2026-11-28T18:00:00')
        ->and($rows['willy']['open_pct'])->toEqualWithDelta(-2, 1e-6)
        ->and($rows['willy']['reasons'])->toBe([])
        // Shown only (owner 9 Dec 2026): the deepest running loss since the start is the -2% of now.
        ->and($rows['willy']['deepest_open_loss_pct'])->toEqual(2);

    // An hour ago, before both closings, the equity was 9,500: -5% running, deeper than now, and still active.
    StrategySnapshot::query()->create(['strategy_account_id' => $account->id, 'equity' => 9_500, 'cash' => 9_500, 'taken_at' => now()->subHour()]);
    $row = collect($this->getJson('/api/reports/selection')->assertOk()->json('strategy_accounts'))->firstWhere('key', 'willy');

    expect($row)->toMatchArray(['status' => 'active', 'deepest_open_loss_pct' => 5]);

    // The one limit on what is open: a running loss as deep as max_open_loss_pct keeps the account out.
    app(SettingsStore::class)->set(['market.selection.max_open_loss_pct' => 1.5]);
    $row = collect($this->getJson('/api/reports/selection')->assertOk()->json('strategy_accounts'))->firstWhere('key', 'willy');

    expect($row)->toMatchArray(['status' => 'failed', 'reasons' => ['Rugi berjalan 2% tidak di bawah 1,5%']]);
});

test('every ported rule reads DEX candles without errors on a 4h close', function () {
    $hourEnd = CarbonImmutable::parse('2026-11-28 08:00', 'UTC')->timestamp;
    mt_srand(7);
    $price = 1.0;
    $rows = [];
    // 130 days of 1h candles and the 4h candles built from them, a random walk.
    for ($t = $hourEnd - 130 * 86400; $t < $hourEnd; $t += 3600) {
        $open = $price;
        $price *= 1 + (mt_rand(-200, 210) / 10000);
        $rows[] = ['token_id' => $this->token->id, 'timeframe' => '1h', 'open_time' => $t, 'open' => $open, 'high' => max($open, $price) * 1.004,
            'low' => min($open, $price) * 0.996, 'close' => $price, 'volume' => mt_rand(1000, 9000)];
    }
    Candle::query()->where('token_id', $this->token->id)->delete();
    foreach (array_chunk($rows, 500) as $chunk) {
        Candle::query()->insert($chunk);
    }
    foreach (array_chunk($rows, 4) as $group) {
        Candle::query()->insert(['token_id' => $this->token->id, 'timeframe' => '4h', 'open_time' => $group[0]['open_time'], 'open' => $group[0]['open'],
            'high' => max(array_column($group, 'high')), 'low' => min(array_column($group, 'low')), 'close' => end($group)['close'], 'volume' => array_sum(array_column($group, 'volume'))]);
    }
    Http::fake(['api.bybit.id/*' => Http::response(bybitDays(CarbonImmutable::parse('2026-11-27', 'UTC'), array_map(fn (int $k): float => 90_000 + 500 * $k, range(0, 49))))]);

    $context = new StrategyContext($hourEnd + 600, $hourEnd, app(BenchmarkTokens::class));
    $position = StrategyPosition::query()->create(['strategy_account_id' => StrategyAccount::factory()->create()->id, 'token_id' => $this->token->id, 'status' => 'open',
        'quantity' => 100, 'remaining' => 100, 'entry_price' => 1, 'stop' => 0.9, 'state' => ['risk' => 0.1], 'entry_reason' => 'uji',
        'opened_at' => now()->subDays(2), 'checked_until' => 0]);

    $rules = require base_path('config/market.php');
    foreach ($rules['strategy_accounts']['strategies'] as $key => $definition) {
        $rule = app($definition['class']);
        $entry = $rule->entry($this->token, $context);
        $exit = $rule->manage($position, $context);
        expect($entry === null || isset($entry['reason']))->toBeTrue("{$key} entry")
            ->and($exit === null || isset($exit['fraction']))->toBeTrue("{$key} manage");
    }
});

test('the strategy accounts page lists each account with its equity and its positions', function () {
    StubStrategy::$entry = ['reason' => 'uji', 'stop' => 0.95];
    app(StrategyRunner::class)->run();
    $user = User::factory()->create();

    $this->getJson('/api/reports/strategy-accounts')->assertUnauthorized();
    $accounts = $this->actingAs($user)->getJson('/api/reports/strategy-accounts')->assertOk()->json('accounts');
    $positions = $this->actingAs($user)->getJson('/api/reports/strategy-accounts/stub')->assertOk()->json('positions');

    expect($accounts[0])->toMatchArray(['key' => 'stub', 'open' => 1, 'closed' => 0, 'is_active' => true])
        ->and($accounts[0]['equity'])->toBeLessThan(10_000)->toBeGreaterThan(9_990)
        ->and($positions[0])->toMatchArray(['status' => 'open', 'entry_price' => 1, 'stop' => 0.95, 'initial_stop' => 0.95, 'entry_reason' => 'uji']);
    $this->actingAs($user)->getJson('/api/reports/strategy-accounts/missing')->assertNotFound();
});

test('a setup the BTC filter holds back is kept with the filter and the plan, for the review', function () {
    config(['market.strategy_accounts.strategies' => ['willy' => ['class' => BtcFilteredStub::class, 'label' => 'Uji', 'kind' => 'experiment']]]);
    StubStrategy::$entry = ['reason' => 'uji', 'stop' => 0.9];
    // BTC's daily closes falling to 27 Nov: under its SMA50.
    Http::fake(['api.bybit.id/*' => Http::response(bybitDays(CarbonImmutable::parse('2026-11-27', 'UTC'), array_map(fn (int $k): float => 100_000 - 500 * $k, range(0, 49))))]);

    app(StrategyRunner::class)->run();

    $blocked = BlockedSetup::query()->sole();
    expect(StrategyPosition::query()->exists())->toBeFalse()
        ->and($blocked->token_id)->toBe($this->token->id)
        ->and($blocked->reasons)->toBe(['BTC di bawah SMA50 harian'])
        ->and($blocked->entry)->toMatchArray(['side' => 'long', 'stop' => 0.9])
        ->and($blocked->entry['reason'])->not->toContain('BTC di atas');
});

test('a daily Supertrend turning up buys with the line as its stop, judged at the daily close only', function () {
    config(['market.strategy_accounts.strategies' => ['supertrend_1d' => ['class' => SupertrendDaily::class, 'label' => 'Supertrend', 'kind' => 'experiment']]]);
    // 00:10 UTC on 28 Nov: the day of 27 Nov has closed. 40 days falling one a day from 2.00, then 27 Nov jumping to 1.75.
    $this->travelTo(CarbonImmutable::parse('2026-11-28 00:10:00', 'UTC'));
    $day = CarbonImmutable::parse('2026-11-27', 'UTC')->timestamp;
    foreach (range(0, 40) as $k) {
        [$open, $high, $low, $close] = $k < 40 ? [2.00 - ($k - 1) / 100, 2.00 - ($k - 1) / 100, 2.00 - ($k + 1) / 100, 2.00 - $k / 100] : [1.61, 1.76, 1.60, 1.75];
        Candle::factory()->for($this->token)->create(['timeframe' => '1d', 'open_time' => $day - (40 - $k) * 86400, 'open' => $open, 'high' => $high, 'low' => $low, 'close' => $close]);
    }
    Candle::factory()->for($this->token)->create(['timeframe' => '1h', 'open_time' => CarbonImmutable::parse('2026-11-27 23:00', 'UTC')->timestamp]);
    $this->token->update(['price_usd' => 1.75, 'price_updated_at' => now()]);

    app(StrategyRunner::class)->run();
    $position = StrategyPosition::query()->sole();
    expect($position->state['stop_at_close'])->toBeTrue()->and($position->stop)->toBeLessThan(1.70)->toBeGreaterThan(1.50);

    // A wick far under the line during the day does not sell.
    quarter($this->token, '2026-11-28 00:15', 1.75, 1.75, 1.40, 1.74);
    $this->travelTo(CarbonImmutable::parse('2026-11-28 00:38:00', 'UTC'));
    app(StrategyRunner::class)->run();

    expect($position->refresh()->status)->toBe(StrategyPosition::OPEN);
});
