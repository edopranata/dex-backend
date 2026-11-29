<?php

use App\Models\Candle;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\Token;
use App\Services\Strategies\AccountAudit;
use App\Services\Strategies\Strategy;
use App\Services\Strategies\StrategyContext;
use Carbon\CarbonImmutable;

/** A 1h rule whose setup the test switches on and off. */
class DexAuditProbe implements Strategy
{
    public static bool $fires = true;

    public function timeframe(): string
    {
        return '1h';
    }

    public function maxHours(): int
    {
        return 48;
    }

    public function tokens(array $eligible, StrategyContext $context): array
    {
        return $eligible;
    }

    public function entry(Token $token, StrategyContext $context): ?array
    {
        return self::$fires ? ['reason' => 'uji', 'stop_pct' => 0.05] : null;
    }

    public function manage(StrategyPosition $position, StrategyContext $context): ?array
    {
        return null;
    }
}

function dexAuditCandles(Token $token, string $from, int $count, array $special = []): void
{
    $t = CarbonImmutable::parse($from, 'UTC')->getTimestamp();
    for ($k = 0; $k < $count; $k++) {
        [$lo, $hi] = $special[$t + $k * 900] ?? [0.99, 1.01];
        Candle::factory()->for($token)->create(['timeframe' => '15m', 'open_time' => $t + $k * 900, 'open' => 1, 'high' => $hi, 'low' => $lo, 'close' => 1]);
    }
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 14:00', 'UTC'));
    DexAuditProbe::$fires = true;
    config(['market.strategy_accounts.strategies' => ['probe' => ['class' => DexAuditProbe::class, 'label' => 'Uji', 'kind' => 'experiment']]]);
    $this->account = StrategyAccount::factory()->create(['key' => 'probe']);
    $this->token = Token::factory()->create(['symbol' => 'UJI']);
});

test('a stop sold at its first touch passes, a stop sold a candle late and an open position past its stop do not', function () {
    $stopBar = CarbonImmutable::parse('2026-11-29 10:00', 'UTC')->getTimestamp();
    dexAuditCandles($this->token, '2026-11-29 08:00', 20, [$stopBar => [0.94, 1.0], CarbonImmutable::parse('2026-11-29 12:00', 'UTC')->getTimestamp() => [0.9, 1.0]]);
    $base = ['strategy_account_id' => $this->account->id, 'token_id' => $this->token->id, 'quantity' => 100, 'remaining' => 0, 'entry_price' => 1.0, 'cost_basis' => 100,
        'stop' => 0.95, 'take_profit' => 1.2, 'entry_reason' => 'uji', 'checked_until' => 0];
    StrategyPosition::query()->create($base + ['status' => 'closed', 'opened_at' => CarbonImmutable::parse('2026-11-29 09:05', 'UTC'), 'closed_at' => CarbonImmutable::createFromTimestamp($stopBar + 900),
        'exit_reason' => 'Stop', 'state' => ['sales' => [['at' => $stopBar + 900, 'price' => 0.95, 'quantity' => 100, 'reason' => 'Stop']]]]);

    expect(app(AccountAudit::class)->run()['issues'])->toBe(0);

    StrategyPosition::query()->create($base + ['status' => 'closed', 'opened_at' => CarbonImmutable::parse('2026-11-29 09:35', 'UTC'), 'closed_at' => CarbonImmutable::createFromTimestamp($stopBar + 1800),
        'exit_reason' => 'Stop', 'state' => ['sales' => [['at' => $stopBar + 1800, 'price' => 0.95, 'quantity' => 100, 'reason' => 'Stop']]]]);
    StrategyPosition::query()->create($base + ['status' => 'open', 'remaining' => 100, 'opened_at' => CarbonImmutable::parse('2026-11-29 11:05', 'UTC'), 'state' => []]);

    expect(implode("\n", app(AccountAudit::class)->run()['accounts'][0]['issues']))
        ->toContain('stop tersentuh di candle 29 Nov 10:00 UTC tetapi baru keluar 29 Nov 10:30 UTC')
        ->toContain('masih terbuka padahal candle 29 Nov 12:00 UTC melewati stop 0.95');
});
