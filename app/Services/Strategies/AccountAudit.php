<?php

namespace App\Services\Strategies;

use App\Models\Candle;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Services\MarketData\BenchmarkTokens;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Daily audit of the strategy accounts (owner, 29 Nov 2026), the FutureSim audit on DEX's 15m candles:
 *  - entries: a 1d rule within two hours after 00:00 UTC (a token's candles of the hour may arrive late); the entry
 *    price inside the 15m candles from 30 minutes before to 15 after, 2% leeway (live DEX prices); the rule asked again
 *    at that time still gives a setup;
 *  - exits by stop or target: the sale at the level or past it (state.sales), the exit candle touching it, and (level
 *    never moved) no earlier 15m candle touching it;
 *  - open positions: no 15m candle of the last two hours (to 30 minutes ago) through the stop or target, candles not
 *    stopped for more than three hours (a token off the Market: ARK 29 Nov), none past its time limit by more than an hour.
 * Auto-follow accounts are audited by audit/dex.php (sections 1, 3, 4). Events of the last 30 minutes wait. Read only.
 */
class AccountAudit
{
    private const LEEWAY = 0.02;

    public function __construct(private BenchmarkTokens $benchmarks) {}

    /**
     * @return array{accounts: list<array{key: string, opened: int, closed: int, open: int, issues: list<string>}>, issues: int}
     */
    public function run(int $hours = 24, ?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $until = $now - 1800;
        $window = [CarbonImmutable::createFromTimestamp($until - $hours * 3600), CarbonImmutable::createFromTimestamp($until)];
        $accounts = [];
        $total = 0;

        foreach ((array) config('market.strategy_accounts.strategies') as $key => $definition) {
            $account = StrategyAccount::query()->where('key', $key)->first();
            if ($account === null || ! $account->is_active) {
                continue;
            }
            $strategy = app($definition['class']);
            $issues = [];
            $opened = StrategyPosition::query()->where('strategy_account_id', $account->id)->where('status', '!=', StrategyPosition::PENDING)
                ->whereBetween('opened_at', $window)->with('token')->get();
            foreach ($opened as $position) {
                $issues = [...$issues, ...$this->entry($position, $strategy)];
            }
            $closed = StrategyPosition::query()->where('strategy_account_id', $account->id)->where('status', StrategyPosition::CLOSED)
                ->whereBetween('closed_at', $window)->with('token')->get();
            foreach ($closed as $position) {
                $issues = [...$issues, ...$this->exit($position)];
            }
            $open = StrategyPosition::query()->where('strategy_account_id', $account->id)->where('status', StrategyPosition::OPEN)->with('token')->get();
            foreach ($open as $position) {
                $issues = [...$issues, ...$this->stillOpen($position, $strategy, $now)];
            }
            $accounts[] = ['key' => $key, 'opened' => $opened->count(), 'closed' => $closed->count(), 'open' => $open->count(), 'issues' => $issues];
            $total += count($issues);
        }

        return ['accounts' => $accounts, 'issues' => $total];
    }

    /**
     * @return list<string>
     */
    private function entry(StrategyPosition $position, Strategy $strategy): array
    {
        $issues = [];
        $symbol = $position->token->symbol;
        $at = $position->opened_at->getTimestamp();
        $limit = isset($position->state['limit']);

        if (! $limit && $strategy->timeframe() === '1d' && $at % 86400 >= 2 * 3600) {
            $issues[] = "{$symbol} #{$position->id}: entry pukul ".gmdate('H:i', $at).' UTC, di luar jendela harian';
        }
        if (! $limit) {
            [$low, $high] = $this->range($position->token_id, $at - 1800, $at + 900);
            // A martingale's entry_price becomes the average after its adds; its first order is state.first.
            $price = (float) ($position->state['first'] ?? $position->entry_price);
            if ($low !== null && ($price < $low * (1 - self::LEEWAY) || $price > $high * (1 + self::LEEWAY))) {
                $issues[] = sprintf('%s #%d: harga masuk %s di luar candle %s-%s', $symbol, $position->id, $price, $low, $high);
            }
        }

        try {
            $when = $limit ? $position->created_at->getTimestamp() : $at;
            $context = new StrategyContext($when, intdiv($when, 3600) * 3600, $this->benchmarks);
            if ($strategy->entry($position->token, $context) === null) {
                $issues[] = "{$symbol} #{$position->id}: aturan tidak memberi setup saat diulang di ".gmdate('d M H:i', $when).' UTC';
            }
        } catch (Throwable $e) {
            $issues[] = "{$symbol} #{$position->id}: aturan gagal diulang ({$e->getMessage()})";
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function exit(StrategyPosition $position): array
    {
        $reason = (string) $position->exit_reason;
        $stop = str_starts_with($reason, 'Stop');
        if (! $stop && $reason !== 'Target') {
            return [];
        }
        $sale = collect($position->state['sales'] ?? [])->last();
        if ($sale === null) {
            return [];
        }

        $issues = [];
        $symbol = $position->token->symbol;
        $level = (float) ($stop ? $position->stop : $position->take_profit);
        $price = (float) $sale['price'];
        $at = $position->closed_at->getTimestamp();
        if ($stop ? $price > $level * (1 + 1e-6) : $price < $level * (1 - 1e-6)) {
            $issues[] = sprintf('%s #%d: %s keluar di %s, belum mencapai level %s', $symbol, $position->id, $reason, $price, $level);
        }
        [$low, $high] = $this->range($position->token_id, $at - 900, $at);
        if ($low !== null && ! ($stop ? $low <= $level : $high >= $level)) {
            $issues[] = sprintf('%s #%d: candle saat %s (%s) tidak menyentuh level %s', $symbol, $position->id, strtolower($reason), gmdate('d M H:i', $at), $level);
        }

        $fixed = $stop ? (($position->state['initial_stop'] ?? $position->stop) == $position->stop && ! ($position->state['stop_at_close'] ?? false)) : ! ($position->state['martingale'] ?? false);
        if ($fixed) {
            $first = Candle::query()->where('token_id', $position->token_id)->where('timeframe', '15m')
                ->where('open_time', '>=', intdiv($position->opened_at->getTimestamp(), 900) * 900)->where('open_time', '<', $at - 900)
                ->where($stop ? 'low' : 'high', $stop ? '<=' : '>=', $level)->orderBy('open_time')->value('open_time');
            if ($first !== null) {
                $issues[] = sprintf('%s #%d: %s tersentuh di candle %s UTC tetapi baru keluar %s UTC', $symbol, $position->id, $stop ? 'stop' : 'target', gmdate('d M H:i', $first), gmdate('d M H:i', $at));
            }
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function stillOpen(StrategyPosition $position, Strategy $strategy, int $now): array
    {
        $issues = [];
        $symbol = $position->token->symbol;
        // A martingale's target moves down with every add: only candles after the last add are judged against it.
        $from = max(intdiv($position->opened_at->getTimestamp(), 900) * 900 + 900, $now - 7200, (int) ($position->state['last_add_at'] ?? 0));
        $bars = Candle::query()->where('token_id', $position->token_id)->where('timeframe', '15m')
            ->where('open_time', '>=', $from)->where('open_time', '<=', $now - 2700)->get(['open_time', 'high', 'low']);
        $stop = $position->stop !== null && ! ($position->state['stop_at_close'] ?? false) ? (float) $position->stop : null;
        $target = $position->take_profit !== null ? (float) $position->take_profit : null;
        foreach ($bars as $bar) {
            if ($stop !== null && $bar->low < $stop) {
                $issues[] = sprintf('%s #%d: masih terbuka padahal candle %s UTC melewati stop %s', $symbol, $position->id, gmdate('d M H:i', $bar->open_time), $stop);
                break;
            }
            if ($target !== null && $bar->high > $target) {
                $issues[] = sprintf('%s #%d: masih terbuka padahal candle %s UTC melewati target %s', $symbol, $position->id, gmdate('d M H:i', $bar->open_time), $target);
                break;
            }
        }
        $last = Candle::query()->where('token_id', $position->token_id)->where('timeframe', '15m')->max('open_time');
        if ($last === null || $now - (int) $last > 3 * 3600) {
            $issues[] = sprintf('%s #%d: candle 15 menit berhenti sejak %s, posisi tidak bisa dinilai', $symbol, $position->id, $last === null ? 'awal' : gmdate('d M H:i', (int) $last).' UTC');
        }
        if ($strategy->maxHours() > 0 && $now - $position->opened_at->getTimestamp() > $strategy->maxHours() * 3600 + 3600) {
            $issues[] = sprintf('%s #%d: lewat batas %d jam', $symbol, $position->id, $strategy->maxHours());
        }

        return $issues;
    }

    /**
     * @return array{0: float|null, 1: float|null}
     */
    private function range(int $tokenId, int $from, int $to): array
    {
        $row = Candle::query()->where('token_id', $tokenId)->where('timeframe', '15m')
            ->where('open_time', '>=', intdiv($from, 900) * 900)->where('open_time', '<', $to)
            ->selectRaw('MIN(low) as lo, MAX(high) as hi')->first();

        return [$row?->lo === null ? null : (float) $row->lo, $row?->hi === null ? null : (float) $row->hi];
    }
}
