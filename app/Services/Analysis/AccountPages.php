<?php

namespace App\Services\Analysis;

use App\Models\EquitySnapshot;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\StrategySnapshot;
use App\Models\User;
use App\Services\Strategies\StrategyBroker;
use App\Services\Trading\PortfolioSummary;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * One page per DEX account (owner, 7 Dec 2026, like the account pages of FutureSim): the seven auto-follow accounts,
 * whose positions are their signal lots as Seleksi akun counts them, and the strategy accounts from FutureSim. Every
 * figure is read from what the accounts already store; nothing here changes an account.
 */
class AccountPages
{
    /** At most this many closed positions are sent, newest first. */
    public const CLOSED_LIMIT = 500;

    private const MAX_CURVE_POINTS = 500;

    public function __construct(
        private AccountReport $report,
        private PortfolioSummary $portfolio,
        private StrategyBroker $broker,
        private PerformanceCalendar $calendar,
    ) {}

    public static function exists(string $key): bool
    {
        return isset(User::AUTO_FOLLOW_ACCOUNTS[$key]) || StrategyAccount::query()->where('key', $key)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function page(string $key): array
    {
        $positions = $this->positions($key);
        $closed = $positions->where('status', 'closed');
        $wins = $closed->where('net_pnl', '>', 0)->count();
        [$account, $snapshots] = isset(User::AUTO_FOLLOW_ACCOUNTS[$key]) ? $this->autoFollow($key) : $this->strategy($key);
        $realized = round((float) $closed->sum('net_pnl'), 2);

        return [
            'account' => [
                ...$account,
                'return_pct' => round(($account['equity'] / $account['starting_balance'] - 1) * 100, 2),
                'realized' => $realized,
                'realized_pct' => round($realized / $account['starting_balance'] * 100, 2),
                'running' => round($account['equity'] - $account['starting_balance'] - $realized, 2),
                'costs' => round((float) $closed->sum('costs'), 2),
                'open' => $positions->whereIn('status', ['open', 'pending'])->count(),
                'closed' => $closed->count(),
                'wins' => $wins,
                'win_rate' => $closed->isEmpty() ? null : round($wins / $closed->count() * 100, 1),
                'max_drawdown_pct' => self::drawdownPct($snapshots->pluck('equity'), $account['starting_balance']),
                'curve_started_at' => $snapshots->first() === null ? null : CarbonImmutable::createFromTimestamp($snapshots->first()['t'])->toIso8601String(),
            ],
            'curve' => self::thin($snapshots),
            'positions' => $positions->whereIn('status', ['open', 'pending'])->values(),
            'closed' => $closed->sortByDesc('closed_at')->take(self::CLOSED_LIMIT)->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function calendar(string $key, ?string $month): array
    {
        $positions = $this->positions($key);
        $closed = $positions->where('status', 'closed')->map(fn (array $p): array => [
            'closed_at' => CarbonImmutable::parse($p['closed_at']), 'symbol' => (string) $p['token']['symbol'],
            'net' => (float) $p['net_pnl'], 'gross' => (float) $p['gross_pnl'], 'costs' => (float) $p['costs'],
        ])->values();
        [$account, $snapshots] = isset(User::AUTO_FOLLOW_ACCOUNTS[$key]) ? $this->autoFollow($key) : $this->strategy($key);

        // As the Berjalan card of the page: equity less the starting balance and what the closed positions made.
        $open = ['positions' => $positions->where('status', 'open')->count(),
            'pnl' => round($account['equity'] - $account['starting_balance'] - (float) $closed->sum('net'), 2)];

        return $this->calendar->month($closed, self::equityAt($snapshots, $account['starting_balance']), CarbonImmutable::parse($account['started_at']), $account['starting_balance'], $open, $month);
    }

    /**
     * Open, waiting and closed positions in one shape for both kinds of account.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function positions(string $key): Collection
    {
        if (isset(User::AUTO_FOLLOW_ACCOUNTS[$key])) {
            return $this->report->lots(User::autoFollower($key), null)->map(fn (array $lot): array => [
                'id' => $lot['id'],
                'token' => $lot['token'],
                'status' => $lot['status'],
                'opened_at' => $lot['bought_at'],
                'closed_at' => $lot['closed_at'],
                'entry_price' => $lot['buy_price'],
                'exit_price' => $lot['exit_price'],
                'amount_usd' => round($lot['amount_usd'], 2),
                'unrealized_usd' => $lot['unrealized_usd'],
                'gross_pnl' => round($lot['pnl_usd'] + $lot['fees_usd'], 4),
                'costs' => $lot['fees_usd'],
                'net_pnl' => $lot['pnl_usd'],
                'r' => $lot['r'],
                'entry_reason' => "Sinyal {$lot['signal']['recommendation']} {$lot['signal']['version']}",
                'exit' => $lot['exit'],
                'exit_reason' => null,
            ]);
        }

        $account = StrategyAccount::query()->where('key', $key)->firstOrFail();

        return StrategyPosition::query()->where('strategy_account_id', $account->id)->where('status', '!=', 'cancelled')
            ->with('token:id,symbol,slug,chain_id,price_usd,price_updated_at')->orderBy('opened_at')->get()
            ->map(function (StrategyPosition $position): array {
                $price = $position->status === StrategyPosition::OPEN ? $this->broker->lastPrice($position->token, $position->entry_price) : null;
                $risk = (float) ($position->state['initial_risk'] ?? 0);

                return [
                    'id' => $position->id,
                    'token' => ['symbol' => $position->token->symbol, 'slug' => $position->token->slug],
                    'status' => $position->status,
                    'opened_at' => $position->opened_at->toIso8601String(),
                    'closed_at' => $position->closed_at?->toIso8601String(),
                    'entry_price' => $position->entry_price,
                    // Not derived from the result: martingale adds change the average the result was made on.
                    'exit_price' => null,
                    'amount_usd' => round($position->cost_basis, 2),
                    'unrealized_usd' => $price === null ? null : round($position->remaining * ($price - $position->entry_price) - $position->costs, 2),
                    'gross_pnl' => round($position->gross_pnl, 4),
                    'costs' => round($position->costs, 4),
                    'net_pnl' => round($position->net_pnl, 4),
                    'r' => $position->status === StrategyPosition::CLOSED && $risk > 0 ? round($position->net_pnl / $risk, 2) : null,
                    'entry_reason' => $position->entry_reason,
                    'exit' => null,
                    'exit_reason' => $position->exit_reason,
                ];
            });
    }

    /**
     * @return array{0: array<string, mixed>, 1: Collection<int, array{t: int, equity: float}>}
     */
    private function autoFollow(string $key): array
    {
        $user = User::autoFollower($key);
        $summary = $this->portfolio->for($user);
        $snapshots = EquitySnapshot::query()->where('user_id', $user->id)->orderBy('sampled_at')->get(['equity_usd', 'sampled_at'])
            ->map(fn (EquitySnapshot $s): array => ['t' => $s->sampled_at->getTimestamp(), 'equity' => (float) $s->equity_usd]);

        return [[
            'key' => $key,
            'label' => User::AUTO_FOLLOW_ACCOUNTS[$key]['label'],
            'type' => 'auto_follow',
            'kind' => null,
            'is_active' => true,
            'started_at' => $user->created_at?->toIso8601String(),
            'starting_balance' => (float) $summary['starting_balance'],
            'equity' => round((float) $summary['equity_usd'], 2),
            'cash' => round((float) $summary['balance_usd'], 2),
            'fees_paid' => round((float) $summary['fees_paid'], 2),
        ], $snapshots];
    }

    /**
     * @return array{0: array<string, mixed>, 1: Collection<int, array{t: int, equity: float}>}
     */
    private function strategy(string $key): array
    {
        $account = StrategyAccount::query()->where('key', $key)->firstOrFail();
        $snapshots = StrategySnapshot::query()->where('strategy_account_id', $account->id)->orderBy('taken_at')->get(['equity', 'taken_at'])
            ->map(fn (StrategySnapshot $s): array => ['t' => $s->taken_at->getTimestamp(), 'equity' => (float) $s->equity]);

        return [[
            'key' => $account->key,
            'label' => $account->label,
            'type' => 'strategy',
            'kind' => $account->kind,
            'is_active' => $account->is_active && isset(config('market.strategy_accounts.strategies')[$account->key]),
            'started_at' => $account->started_at->toIso8601String(),
            'starting_balance' => (float) $account->starting_balance,
            'equity' => round($this->broker->equity($account), 2),
            'cash' => round($account->cash, 2),
            'fees_paid' => round($account->fees_paid, 2),
        ], $snapshots];
    }

    /**
     * The equity just before a moment: the last snapshot before it, else the starting balance.
     *
     * @param  Collection<int, array{t: int, equity: float}>  $snapshots  Oldest first.
     * @return Closure(CarbonImmutable): float
     */
    private static function equityAt(Collection $snapshots, float $startingBalance): Closure
    {
        return function (CarbonImmutable $moment) use ($snapshots, $startingBalance): float {
            $last = $snapshots->last(fn (array $s): bool => $s['t'] < $moment->getTimestamp());

            return $last === null ? $startingBalance : $last['equity'];
        };
    }

    /**
     * @param  Collection<int, array{t: int, equity: float}>  $snapshots
     * @return Collection<int, array{t: int, equity: float}>
     */
    private static function thin(Collection $snapshots): Collection
    {
        $step = max(1, (int) ceil($snapshots->count() / self::MAX_CURVE_POINTS));

        return $snapshots->filter(fn (array $s, int $i): bool => $i % $step === 0 || $i === $snapshots->count() - 1)->values();
    }

    /**
     * The deepest fall from a peak of the recorded equity, in percent; the starting balance is the first peak.
     *
     * @param  Collection<int, float>  $equity
     */
    private static function drawdownPct(Collection $equity, float $startingBalance): ?float
    {
        if ($equity->isEmpty()) {
            return null;
        }
        $peak = $startingBalance;
        $worst = 0.0;
        foreach ($equity as $value) {
            $peak = max($peak, $value);
            $worst = max($worst, $peak > 0 ? ($peak - $value) / $peak * 100 : 0.0);
        }

        return round($worst, 2);
    }
}
