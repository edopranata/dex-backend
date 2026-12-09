<?php

namespace App\Services\Analysis;

use App\Models\EquitySnapshot;
use App\Models\Signal;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\StrategySnapshot;
use App\Models\User;
use App\Services\Strategies\StrategyBroker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Judges the auto-follow accounts against the selection limits in config market.selection (owner, 28 Nov 2026): enough
 * closed lots of the current strategy version, their profit as % of the starting balance (owner 29 Nov 2026: the win
 * rate is shown, no longer required) and an average R per lot after fees, gas and price impact,
 * and a drawdown.
 *
 * Owner 3 Dec 2026: the limits count closed lots and positions only. Profit is their net over the starting balance and
 * the drawdown is the largest fall of that realized balance, in the order they closed. What is still open (at the
 * price) is shown apart as the running profit. Only one limit looks at it (owner,
 * same day): a running loss as deep as max_open_loss_pct % of the starting balance keeps an account out.
 *
 * A lot's R is the one AccountReport gives (realized P&L over the risk at entry, to the signal's stop). A lot wins above
 * +0.05R and is even within ±0.05R; one without R wins above zero. The win rate is wins over all closed lots, even ones
 * included. The same figures over every version are shown next to them for reference.
 */
class AccountSelection
{
    public const ACTIVE = 'active';

    public const INSUFFICIENT = 'insufficient';

    public const FAILED = 'failed';

    private const EVEN_R = 0.05;

    public function __construct(private AccountReport $report, private StrategyBroker $broker) {}

    /**
     * @return array{limits: array{min_trades: int, min_return_pct: float, min_avg_r: float, max_drawdown_pct: float, max_open_loss_pct: float}, version: string, accounts: list<array<string, mixed>>}
     */
    public function build(): array
    {
        $limits = self::limits();
        $version = StrategyVersion::current();
        $versionStart = Signal::query()->where('strategy_version', $version)->min('created_at');
        $rows = [];

        foreach (User::AUTO_FOLLOW_ACCOUNTS as $key => $definition) {
            $account = User::query()->where('email', $definition['email'])->first();

            if ($account !== null) {
                $rows[] = $this->judge($key, $definition['label'], $account, $version, $limits, $versionStart === null ? null : Carbon::parse($versionStart)->getTimestamp());
            }
        }

        $strategies = StrategyAccount::query()->where('is_active', true)->where('kind', '!=', 'benchmark')->orderBy('id')->get()
            ->map(fn (StrategyAccount $account): array => $this->judgeStrategy($account, $limits));

        return [
            'limits' => $limits,
            'version' => $version,
            // The current version's first signal: the auto-follow accounts are judged from then on.
            'version_started_at' => $versionStart === null ? null : Carbon::parse($versionStart)->toIso8601String(),
            'accounts' => self::sorted($rows),
            'strategy_accounts' => self::sorted($strategies->all()),
        ];
    }

    /**
     * @return array{min_trades: int, min_return_pct: float, min_avg_r: float, max_drawdown_pct: float, max_open_loss_pct: float}
     */
    public static function limits(): array
    {
        return [
            'min_trades' => (int) config('market.selection.min_trades'),
            'min_return_pct' => (float) config('market.selection.min_return_pct'),
            'min_avg_r' => (float) config('market.selection.min_avg_r'),
            'max_drawdown_pct' => (float) config('market.selection.max_drawdown_pct'),
            'max_open_loss_pct' => (float) config('market.selection.max_open_loss_pct'),
        ];
    }

    /**
     * @param  array{min_trades: int, min_return_pct: float, min_avg_r: float, max_drawdown_pct: float, max_open_loss_pct: float}  $limits
     * @return array<string, mixed>
     */
    private function judge(string $key, string $label, User $account, string $version, array $limits, ?int $versionStart = null): array
    {
        $lots = $this->report->lots($account, null);
        $versionLots = $lots->filter(fn (array $lot): bool => $lot['signal']['version'] === $version);
        $current = $this->tally($versionLots);
        $start = max(1.0, (float) config('market.simulator.starting_balance'));
        $closedLots = $versionLots->where('status', 'closed')->sortBy('closed_at');
        $openLots = $versionLots->where('status', 'open');
        // Realized: this version's closed lots. Running: what its open lots have sold so far plus the rest at the price.
        $drawdown = self::realizedDrawdownPct($start, $closedLots->pluck('pnl_usd')->map(fn (mixed $pnl): float => (float) $pnl)->values()->all());
        $returnPct = round((float) $closedLots->sum('pnl_usd') / $start * 100, 2);
        $openPct = round(((float) $openLots->sum('pnl_usd') + (float) $openLots->sum('unrealized_usd')) / $start * 100, 2);
        // The deepest running loss since this version's first signal: the equity less the starting balance and every lot
        // closed by then (all versions, as the equity holds them); a lot of an older version still open counts as running.
        $deepest = self::deepestOpenLoss(
            $start,
            EquitySnapshot::query()->where('user_id', $account->id)->when($versionStart !== null, fn ($query) => $query->where('sampled_at', '>=', date('Y-m-d H:i:s', $versionStart)))
                ->orderBy('sampled_at')->toBase()->get(['sampled_at', 'equity_usd'])
                ->map(fn (object $snapshot): array => [strtotime((string) $snapshot->sampled_at.' UTC'), (float) $snapshot->equity_usd])->all(),
            $lots->where('status', 'closed')->sortBy('closed_at')->map(fn (array $lot): array => [strtotime((string) $lot['closed_at']), (float) $lot['pnl_usd']])->values()->all(),
            $openPct,
            now()->getTimestamp(),
        );
        $closed = $current['closed'];
        $reasons = [];

        if ($closed < $limits['min_trades']) {
            $status = self::INSUFFICIENT;
            $reasons[] = "Baru {$closed} dari {$limits['min_trades']} lot selesai di versi ini";
        } else {
            if ($returnPct <= $limits['min_return_pct']) {
                $reasons[] = 'Profit '.self::decimal($returnPct).'% tidak di atas '.self::decimal($limits['min_return_pct']).'%';
            }

            if ($current['avg_r'] !== null && $current['avg_r'] < $limits['min_avg_r']) {
                $reasons[] = 'Rata-rata '.self::signedR($current['avg_r']).' di bawah '.self::signedR($limits['min_avg_r']);
            }

            if ($drawdown >= $limits['max_drawdown_pct']) {
                $reasons[] = 'Drawdown '.self::decimal($drawdown).'% tidak di bawah '.self::decimal($limits['max_drawdown_pct']).'%';
            }
            if ($openPct <= -$limits['max_open_loss_pct']) {
                $reasons[] = 'Rugi berjalan '.self::decimal(-$openPct).'% tidak di bawah '.self::decimal($limits['max_open_loss_pct']).'%';
            }

            $status = $reasons === [] ? self::ACTIVE : self::FAILED;
        }

        return [
            'key' => $key,
            'label' => $label,
            'status' => $status,
            'reasons' => $reasons,
            ...$current,
            'open' => $lots->where('status', 'open')->count(),
            'drawdown_pct' => $drawdown,
            'return_pct' => $returnPct,
            'open_pct' => $openPct,
            'deepest_open_loss_pct' => $deepest['pct'],
            'deepest_open_loss_at' => $deepest['at'] === null ? null : date(DATE_ATOM, $deepest['at']),
            'all_versions' => array_intersect_key($this->tally($lots), array_flip(['closed', 'win_rate', 'avg_r'])),
            'account_started_at' => $account->created_at?->toIso8601String(),
        ];
    }

    /**
     * A strategy account from FutureSim (28 Nov 2026) on its closed positions, as FutureSim judges its own: R is the net
     * result over the risk at entry; a position without a stop has no R and counts as won above zero.
     *
     * @param  array{min_trades: int, min_return_pct: float, min_avg_r: float, max_drawdown_pct: float, max_open_loss_pct: float}  $limits
     * @return array<string, mixed>
     */
    private function judgeStrategy(StrategyAccount $account, array $limits): array
    {
        $positions = StrategyPosition::query()->where('strategy_account_id', $account->id)->orderBy('closed_at')->orderBy('id')
            ->get(['status', 'state', 'net_pnl', 'cost_basis', 'closed_at']);
        $closed = $positions->where('status', StrategyPosition::CLOSED);
        $lots = $closed->map(function (StrategyPosition $position): array {
            $risk = (float) ($position->state['initial_risk'] ?? 0);

            return ['status' => 'closed', 'r' => $risk > 0 ? round($position->net_pnl / $risk, 2) : null, 'pnl_usd' => $position->net_pnl];
        });
        $tally = $this->tally($lots->values());
        $pcts = $closed->filter(fn (StrategyPosition $p): bool => $p->cost_basis > 0)->map(fn (StrategyPosition $p): float => $p->net_pnl / $p->cost_basis * 100);
        $start = (float) $account->starting_balance;
        $nets = $closed->map(fn (StrategyPosition $p): float => (float) $p->net_pnl)->values()->all();
        $drawdown = self::realizedDrawdownPct($start, $nets);
        $returnPct = $start > 0 ? round(array_sum($nets) / $start * 100, 2) : 0.0;
        $openPct = $start > 0 ? round(($this->broker->equity($account) / $start - 1) * 100 - $returnPct, 2) : 0.0;
        $deepest = self::deepestOpenLoss(
            $start,
            StrategySnapshot::query()->where('strategy_account_id', $account->id)->orderBy('taken_at')->toBase()->get(['taken_at', 'equity'])
                ->map(fn (object $snapshot): array => [strtotime((string) $snapshot->taken_at.' UTC'), (float) $snapshot->equity])->all(),
            $closed->map(fn (StrategyPosition $p): array => [(int) $p->closed_at?->getTimestamp(), (float) $p->net_pnl])->values()->all(),
            $openPct,
            now()->getTimestamp(),
        );
        [$status, $reasons] = $this->verdict($tally, $drawdown, $returnPct, $openPct, $limits, 'trade selesai', partial: $tally['r_trades'] < $tally['closed']);

        return [
            'key' => $account->key,
            'label' => $account->label,
            'kind' => $account->kind,
            'status' => $status,
            'reasons' => $reasons,
            ...$tally,
            'open' => $positions->where('status', StrategyPosition::OPEN)->count(),
            'pending' => $positions->where('status', StrategyPosition::PENDING)->count(),
            'avg_pct' => $pcts->isEmpty() ? null : round((float) $pcts->avg(), 2),
            'drawdown_pct' => $drawdown,
            'return_pct' => $returnPct,
            'open_pct' => $openPct,
            'deepest_open_loss_pct' => $deepest['pct'],
            'deepest_open_loss_at' => $deepest['at'] === null ? null : date(DATE_ATOM, $deepest['at']),
            'started_at' => $account->started_at->toIso8601String(),
        ];
    }

    /**
     * Status and reasons from a tally and the drawdown.
     *
     * @param  array{closed: int, wins: int, even: int, losses: int, win_rate: float|null, avg_r: float|null, r_trades: int}  $tally
     * @param  float  $returnPct  Realized profit since the start, % of the starting balance.
     * @param  float  $openPct  Running profit of what is still open, % of the starting balance.
     * @param  array{min_trades: int, min_return_pct: float, min_avg_r: float, max_drawdown_pct: float, max_open_loss_pct: float}  $limits
     * @return array{0: string, 1: list<string>}
     */
    private function verdict(array $tally, float $drawdown, float $returnPct, float $openPct, array $limits, string $unit, bool $partial = false): array
    {
        $closed = $tally['closed'];
        if ($closed < $limits['min_trades']) {
            return [self::INSUFFICIENT, ["Baru {$closed} dari {$limits['min_trades']} {$unit}"]];
        }

        $reasons = [];
        if ($returnPct <= $limits['min_return_pct']) {
            $reasons[] = 'Profit '.self::decimal($returnPct).'% tidak di atas '.self::decimal($limits['min_return_pct']).'%';
        }
        // R only from trades with a stop; an account without stops (trend, martingale) is judged on profit and drawdown.
        if ($tally['avg_r'] !== null && $tally['avg_r'] < $limits['min_avg_r']) {
            $reasons[] = 'Rata-rata '.self::signedR($tally['avg_r']).' di bawah '.self::signedR($limits['min_avg_r']).($partial ? ' (trade ber-stop)' : '');
        }
        if ($drawdown >= $limits['max_drawdown_pct']) {
            $reasons[] = 'Drawdown '.self::decimal($drawdown).'% tidak di bawah '.self::decimal($limits['max_drawdown_pct']).'%';
        }
        if ($openPct <= -$limits['max_open_loss_pct']) {
            $reasons[] = 'Rugi berjalan '.self::decimal(-$openPct).'% tidak di bawah '.self::decimal($limits['max_open_loss_pct']).'%';
        }

        return [$reasons === [] ? self::ACTIVE : self::FAILED, $reasons];
    }

    /**
     * Active first, then failed, then waiting for data; more closed trades first within each.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $rows): array
    {
        return collect($rows)->sortBy(fn (array $row): string => match ($row['status']) {
            self::ACTIVE => '0', self::FAILED => '1', default => '2',
        }.str_pad((string) (100000 - $row['closed']), 6, '0', STR_PAD_LEFT))->values()->all();
    }

    /**
     * The deepest running loss since the start as a positive % of the starting balance (0 when nothing open was ever under
     * water), and when: at each equity snapshot and now, the equity less the starting balance and the nets closed by then.
     * Only shown (owner 9 Dec 2026). A dip between two snapshots is not seen.
     *
     * @param  list<array{0: int, 1: float}>  $snapshots  [time, equity], oldest first.
     * @param  list<array{0: int, 1: float}>  $closes  [close time, net], oldest first.
     * @return array{pct: float, at: int|null}
     */
    public static function deepestOpenLoss(float $start, array $snapshots, array $closes, float $openPctNow, int $now): array
    {
        if ($start <= 0) {
            return ['pct' => 0.0, 'at' => null];
        }

        $worst = 0.0;
        $at = null;
        $realized = 0.0;
        $next = 0;
        foreach ($snapshots as [$time, $equity]) {
            while ($next < count($closes) && $closes[$next][0] <= $time) {
                $realized += $closes[$next++][1];
            }
            $loss = -($equity - $start - $realized) / $start * 100;
            if ($loss > $worst) {
                [$worst, $at] = [$loss, $time];
            }
        }
        if (-$openPctNow > $worst) {
            [$worst, $at] = [-$openPctNow, $now];
        }

        return round($worst, 2) > 0 ? ['pct' => round($worst, 2), 'at' => $at] : ['pct' => 0.0, 'at' => null];
    }

    /**
     * Largest fall from a peak of the realized balance: the starting balance plus each closed lot's or position's net, in
     * the order they closed.
     *
     * @param  list<float>  $nets
     */
    public static function realizedDrawdownPct(float $start, array $nets): float
    {
        $balance = $peak = $start;
        $worst = 0.0;

        foreach ($nets as $net) {
            $balance += $net;
            $peak = max($peak, $balance);
            $worst = max($worst, $peak > 0 ? ($peak - $balance) / $peak * 100 : 0.0);
        }

        return round($worst, 2);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lots
     * @return array{closed: int, wins: int, even: int, losses: int, win_rate: float|null, avg_r: float|null, r_trades: int}
     */
    private function tally(Collection $lots): array
    {
        $wins = $even = $losses = 0;
        $rs = [];

        foreach ($lots->where('status', 'closed') as $lot) {
            if ($lot['r'] === null) {
                $lot['pnl_usd'] > 0 ? $wins++ : $losses++;

                continue;
            }

            $rs[] = (float) $lot['r'];
            match (true) {
                $lot['r'] > self::EVEN_R => $wins++,
                $lot['r'] >= -self::EVEN_R => $even++,
                default => $losses++,
            };
        }

        $closed = $wins + $even + $losses;

        return [
            'closed' => $closed,
            'wins' => $wins,
            'even' => $even,
            'losses' => $losses,
            'win_rate' => $closed > 0 ? round($wins / $closed * 100, 1) : null,
            'avg_r' => $rs === [] ? null : round(array_sum($rs) / count($rs), 2),
            'r_trades' => count($rs),
        ];
    }

    /**
     * A number the Indonesian way for the reasons: decimal comma, no trailing zeros (48,9; 80; 15,54).
     */
    private static function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }

    private static function signedR(float $value): string
    {
        return ($value >= 0 ? '+' : '−').number_format(abs($value), 2, ',', '.').'R';
    }
}
