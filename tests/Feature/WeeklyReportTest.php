<?php

use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\Token;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;

test('the weekly report lists the auto-follow accounts, each traded strategy account, and the idle ones on one line', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 00:45:00', 'UTC'));
    Http::fake(['*' => Http::response(['retCode' => 0, 'result' => ['list' => []]])]);
    $token = Token::factory()->create();
    $active = StrategyAccount::factory()->create(['key' => 'martingale_long', 'cash' => 10_120, 'fees_paid' => 35]);
    // One closed 6 hours inside the week (a shifted cut-off would drop it), one closed before.
    foreach ([[now()->subDays(7)->addHours(6), 150.0], [now()->subDays(10), -30.0]] as [$closedAt, $net]) {
        StrategyPosition::query()->create([
            'strategy_account_id' => $active->id, 'token_id' => $token->id, 'status' => 'closed', 'quantity' => 1, 'remaining' => 0,
            'entry_price' => 1, 'cost_basis' => 100, 'state' => [], 'entry_reason' => 'uji', 'opened_at' => $closedAt->copy()->subDay(),
            'checked_until' => 0, 'closed_at' => $closedAt, 'net_pnl' => $net,
        ]);
    }
    StrategyAccount::factory()->create(['key' => 'ttm_squeeze_long']);

    $this->artisan('app:weekly-report', ['--print' => true])
        ->expectsOutputToContain('Auto-follow')
        ->expectsOutputToContain('• martingale_long: 1/2 trade · profit +1,2% · R – · DD 0,3% · biaya 0,35%')
        ->expectsOutputToContain('Belum pernah masuk (1): ttm_squeeze_long')
        ->assertSuccessful();
});

test('the weekly report goes out every Sunday morning', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'app:weekly-report'));

    expect($event->expression)->toBe('45 7 * * 0')->and($event->timezone)->toBe('Asia/Jakarta');
});
