<?php

namespace App\Services\Notifications;

use App\Models\BlockedSetup;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\User;
use App\Services\Analysis\AccountReport;
use App\Services\Analysis\AccountSelection;
use App\Services\Strategies\MarketSnapshot;
use Illuminate\Support\Carbon;

/**
 * The weekly report of the system accounts under the 10-week evaluation (owner, 29 Nov 2026,
 * docs/EVALUASI_AKUN_SISTEM.md in the shared repo), sent every Sunday and printed for the weekly audit: the market of
 * the week, then per account its trades this week and in total, profit, R per trade and drawdown (strategy accounts
 * also their costs). Auto-follow accounts count the lots of the current strategy version. Accounts that never traded
 * are listed on one line.
 */
class WeeklyReport
{
    public function __construct(
        private TelegramNotifier $notifier,
        private AccountSelection $selection,
        private AccountReport $report,
        private MarketSnapshot $snapshot,
    ) {}

    public function send(): int
    {
        return $this->notifier->weeklyReport($this->message());
    }

    public function message(): string
    {
        $since = now()->subDays(7);
        $selection = $this->selection->build();
        $lines = [
            '📅 <b>'.e((string) config('app.name')).': laporan mingguan akun sistem</b>',
            e($since->copy()->timezone('Asia/Jakarta')->format('j M').' – '.now('Asia/Jakarta')->format('j M Y')),
            $this->marketLine(),
            '',
            '<b>Auto-follow '.e($selection['version']).'</b>',
        ];

        foreach ($selection['accounts'] as $row) {
            $user = User::query()->where('email', User::AUTO_FOLLOW_ACCOUNTS[$row['key']]['email'] ?? '')->first();
            $week = $user === null ? 0 : $this->report->lots($user, null)
                ->filter(fn (array $lot): bool => $lot['signal']['version'] === $selection['version'] && $lot['closed_at'] !== null && Carbon::parse($lot['closed_at'])->gte($since))
                ->count();
            $lines[] = '• <b>'.e($row['key']).'</b>: '.$week.'/'.$row['closed'].' lot · profit '.self::signed($row['return_pct']).'%'.($row['open'] > 0 ? ' (berjalan '.self::signed($row['open_pct']).'%, bersih '.self::signed(round($row['return_pct'] + $row['open_pct'], 2)).'%)' : '').' · '.self::r($row['avg_r'])
                .' · DD '.self::decimal($row['drawdown_pct']).'%'.($row['open'] > 0 ? " · {$row['open']} terbuka" : '');
        }

        $lines[] = '';
        $lines[] = '<b>Akun strategi</b>';
        $idle = [];
        foreach ($selection['strategy_accounts'] as $row) {
            $account = StrategyAccount::query()->where('key', $row['key'])->first();
            if ($account === null) {
                continue;
            }
            if ($row['closed'] === 0 && $row['open'] === 0 && $row['pending'] === 0) {
                $idle[] = $row['key'];

                continue;
            }

            $week = StrategyPosition::query()->where('strategy_account_id', $account->id)->where('status', StrategyPosition::CLOSED)->where('closed_at', '>=', $since)->count();
            $costs = $account->starting_balance > 0 ? $account->fees_paid / $account->starting_balance * 100 : 0.0;
            $lines[] = '• <b>'.e($row['key']).'</b>: '.$week.'/'.$row['closed'].' trade · profit '.self::signed($row['return_pct']).'%'.($row['open'] > 0 ? ' (berjalan '.self::signed($row['open_pct']).'%, bersih '.self::signed(round($row['return_pct'] + $row['open_pct'], 2)).'%)' : '').' · '.self::r($row['avg_r'])
                .' · DD '.self::decimal($row['drawdown_pct']).'% · biaya '.self::decimal($costs).'%'.($row['open'] > 0 ? " · {$row['open']} terbuka" : '');
        }

        if ($idle !== []) {
            $lines[] = 'Belum pernah masuk ('.count($idle).'): '.e(implode(', ', $idle));
        }

        // Setups a BTC filter held back this week (the review asks whether following BTC's trend helps).
        $blocked = BlockedSetup::query()->where('blocked_at', '>=', $since)->get(['strategy_account_id'])->countBy('strategy_account_id');
        if ($blocked->isNotEmpty()) {
            $keys = StrategyAccount::query()->whereIn('id', $blocked->keys())->pluck('key', 'id');
            $lines[] = 'Ditahan filter BTC minggu ini: '.e($blocked->sortDesc()->map(fn (int $n, int $id): string => ($keys[$id] ?? $id)." {$n}")->implode(', '));
        }
        $lines[] = '';
        $lines[] = '<i>trade minggu ini/total · profit (auto-follow: lot versi ini; akun strategi: sejak mulai, % modal; bersih = selesai + berjalan) · R per trade · drawdown · biaya (% modal)</i>';

        return implode("\n", $lines);
    }

    /**
     * The same report as plain text, for the weekly audit.
     */
    public function plain(): string
    {
        return html_entity_decode(strip_tags($this->message()), ENT_QUOTES);
    }

    private function marketLine(): string
    {
        $market = $this->snapshot->market(now()->getTimestamp());
        $trend = ['up' => 'naik', 'down' => 'turun', 'flat' => 'datar'];
        $parts = [];

        if (isset($market['btc']['gap_pct'])) {
            $parts[] = 'BTC '.self::signed($market['btc']['gap_pct']).'% dari SMA50';
        }
        if (isset($market['btc']['trend_4h'])) {
            $parts[] = 'tren 4 jam '.$trend[$market['btc']['trend_4h']];
        }
        if (isset($market['fear_greed'])) {
            $parts[] = 'Fear & Greed '.$market['fear_greed'];
        }
        if (isset($market['global']['btc_dominance'])) {
            $parts[] = 'dominasi BTC '.self::decimal($market['global']['btc_dominance']).'%'
                .(isset($market['global']['btc_dominance_change_7d']) ? ' ('.self::signed($market['global']['btc_dominance_change_7d']).' dalam 7 hari)' : '');
        }
        if (isset($market['global']['altcoin_season'])) {
            $parts[] = 'altseason CMC '.(int) $market['global']['altcoin_season'];
        }

        return 'Pasar: '.($parts === [] ? 'data belum ada' : implode(', ', $parts));
    }

    private static function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }

    private static function signed(float $value): string
    {
        return ($value > 0 ? '+' : '').self::decimal($value);
    }

    private static function r(?float $value): string
    {
        return $value === null ? 'R –' : ($value >= 0 ? '+' : '−').number_format(abs($value), 2, ',', '.').'R';
    }
}
