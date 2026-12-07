<?php

use App\Models\Order;
use App\Models\Signal;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\StrategySnapshot;
use App\Models\Token;
use App\Models\User;
use App\Services\Admin\SettingsStore;
use App\Services\Trading\TradingService;
use Carbon\CarbonImmutable;

/**
 * A closed position of a strategy account at a UTC time: its price move, costs 0.12 and net.
 */
function pageClosed(StrategyAccount $account, Token $token, string $utc, float $net, string $status = 'closed'): void
{
    $at = CarbonImmutable::parse($utc, 'UTC');
    StrategyPosition::query()->create([
        'strategy_account_id' => $account->id, 'token_id' => $token->id, 'status' => $status, 'quantity' => 100, 'remaining' => 0, 'entry_price' => 1.0,
        'cost_basis' => 100, 'state' => [], 'entry_reason' => 'uji', 'opened_at' => $at->subHour(), 'checked_until' => 0, 'closed_at' => $at,
        'exit_reason' => 'Target', 'gross_pnl' => $net + 0.12, 'costs' => 0.12, 'net_pnl' => $net,
    ]);
}

test('a strategy account page shows its figures, positions and a WIB calendar whose net is the price move less the costs', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 05:00', 'UTC'));
    config(['market.strategy_accounts.strategies' => ['probe' => ['label' => 'Uji', 'kind' => 'experiment']]]);
    $account = StrategyAccount::factory()->create(['key' => 'probe', 'starting_balance' => 1000, 'cash' => 931, 'started_at' => CarbonImmutable::parse('2026-11-25', 'UTC')]);
    $token = Token::factory()->create(['symbol' => 'UJI', 'price_usd' => 1.1, 'price_updated_at' => now()]);
    StrategySnapshot::query()->create(['strategy_account_id' => $account->id, 'equity' => 1000, 'cash' => 1000, 'taken_at' => CarbonImmutable::parse('2026-11-30 16:53', 'UTC')]);
    StrategySnapshot::query()->create(['strategy_account_id' => $account->id, 'equity' => 1250, 'cash' => 1250, 'taken_at' => CarbonImmutable::parse('2026-12-07 16:53', 'UTC')]);

    pageClosed($account, $token, '2026-12-01 03:00', 10);       // 1 Dec 10.00 WIB
    pageClosed($account, $token, '2026-12-01 16:30', -4);       // 1 Dec 23.30 WIB
    pageClosed($account, $token, '2026-12-07 17:30', 25);       // 8 Dec 00.30 WIB
    pageClosed($account, $token, '2026-12-02 03:00', 99, 'cancelled');
    StrategyPosition::query()->create([
        'strategy_account_id' => $account->id, 'token_id' => $token->id, 'status' => 'open', 'quantity' => 100, 'remaining' => 100, 'entry_price' => 1.0,
        'cost_basis' => 100.12, 'state' => [], 'entry_reason' => 'uji', 'opened_at' => now()->subHour(), 'checked_until' => 0, 'costs' => 0.12, 'net_pnl' => -0.12,
    ]);

    $this->getJson('/api/reports/account-pages/probe')->assertUnauthorized();
    $this->actingAs(User::factory()->create());

    $page = $this->getJson('/api/reports/account-pages/probe')->assertOk()->json();
    expect($page['account'])->toMatchArray(['label' => 'Akun strategi uji', 'type' => 'strategy', 'equity' => 1041, 'return_pct' => 4.1, 'realized' => 31,
        'closed' => 3, 'wins' => 2, 'open' => 1, 'max_drawdown_pct' => 0])
        ->and($page['positions'])->toHaveCount(1)
        ->and($page['positions'][0]['unrealized_usd'])->toEqual(9.88)
        ->and(collect($page['closed'])->pluck('net_pnl')->all())->toEqual([25, -4, 10])
        ->and($page['curve'])->toHaveCount(2);

    $calendar = $this->getJson('/api/reports/account-pages/probe/calendar?month=2026-12')->assertOk()->json();
    $day = fn (string $date): array => collect($calendar['days'])->firstWhere('date', $date);
    expect($day('2026-12-01'))->toMatchArray(['pnl' => 6, 'gross' => 6.24, 'costs' => 0.24, 'pct' => 0.6, 'positions' => 2])
        ->and($day('2026-12-08'))->toMatchArray(['pnl' => 25, 'gross' => 25.12, 'pct' => 2, 'positions' => 1])
        ->and($calendar)->toMatchArray(['total' => 31, 'gross' => 31.36, 'costs' => 0.36, 'profit' => 35.24, 'profit_positions' => 2, 'loss' => -3.88, 'loss_positions' => 1])
        ->and($calendar['summary'])->toMatchArray(['positions' => 3, 'wins' => 2, 'losses' => 1, 'avg' => 10.3333, 'days_up' => 2])
        // The open position: 1041 equity - 1000 start - 31 realized.
        ->and($calendar['open'])->toEqual(['positions' => 1, 'pnl' => 10]);

    $this->getJson('/api/reports/account-pages/probe/calendar?month=2026-13')->assertUnprocessable();
    $this->getJson('/api/reports/account-pages/nope')->assertNotFound();
});

test('an auto-follow account page counts each signal lot, with the fees of its buy and sale as the costs', function () {
    app(SettingsStore::class)->set(['market.autofollow.enabled' => true, 'market.autofollow.amount_usd' => 100, 'market.autofollow.risk_pct' => 0, 'market.autofollow.max_open_positions' => 0, 'market.simulator.starting_balance' => 10_000]);
    foreach (array_keys(User::AUTO_FOLLOW_ACCOUNTS) as $key) {
        User::autoFollower($key)->forceFill(['created_at' => now()->subDay()])->save();
    }
    $token = Token::factory()->create(['price_usd' => 2.0, 'price_updated_at' => now(), 'liquidity_usd' => 10_000_000]);
    $signal = Signal::factory()->for($token)->active(2.0)->create(['recommendation' => 'BUY', 'entry_low' => 1.95, 'entry_high' => 2.05, 'stop_loss' => 1.8, 'take_profit_1' => 2.3, 'take_profit_2' => 2.5, 'take_profit_3' => 2.8]);
    $account = User::autoFollower('buy');
    $buy = $account->orders()->where('signal_id', $signal->id)->where('side', 'buy')->sole();
    app(TradingService::class)->execute(Order::where('parent_id', $buy->id)->where('type', 'stop_loss')->where('status', 'pending')->firstOrFail(), 1.8);

    $this->actingAs(User::factory()->create());
    $page = $this->getJson('/api/reports/account-pages/buy')->assertOk()->json();
    $lot = $page['closed'][0];
    $fees = (float) $account->orders()->where('status', 'filled')->sum('fee_usd');

    expect($page['account'])->toMatchArray(['type' => 'auto_follow', 'closed' => 1, 'wins' => 0, 'open' => 0])
        ->and($lot['costs'])->toEqualWithDelta($fees, 0.0001)
        ->and($lot['gross_pnl'] - $lot['costs'])->toEqualWithDelta($lot['net_pnl'], 0.0001)
        ->and($lot['net_pnl'])->toBeLessThan(0);
});
