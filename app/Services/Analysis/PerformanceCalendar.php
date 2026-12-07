<?php

namespace App\Services\Analysis;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * Realized results per day of a month in WIB, like a broker's trading performance calendar (owner, 7 Dec 2026, as in
 * FutureSim). A closed position counts on the day it closed. Each day, week and the month carry three amounts that add
 * up: the price move (`gross`), the costs (fees, gas and price impact, `costs`) and the net result (`pnl` = gross -
 * costs). The month's profit and loss split the price move by position, so profit + loss = gross. A percent is the net
 * result against the equity at the start of that day, week or month. The month's amounts are the sums of its days, so
 * a card and its cells round alike; `open` is what the open positions stand at now (owner, 7 Dec 2026).
 */
class PerformanceCalendar
{
    public const TIMEZONE = 'Asia/Jakarta';

    /**
     * @param  Collection<int, array{closed_at: CarbonImmutable, symbol: string, net: float, gross: float, costs: float}>  $closed  The account's closed positions.
     * @param  Closure(CarbonImmutable): float  $equityAt  The account's equity just before a moment.
     * @param  array{positions: int, pnl: float}  $open  The open positions and their running result now.
     * @return array<string, mixed>
     */
    public function month(Collection $closed, Closure $equityAt, CarbonImmutable $startedAt, float $startingBalance, array $open, ?string $month = null): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $start = $month === null ? $now->startOfMonth() : CarbonImmutable::createFromFormat('!Y-m', $month, self::TIMEZONE);
        $end = $start->addMonth();
        $startedAt = $startedAt->timezone(self::TIMEZONE);

        $positions = $closed->filter(fn (array $p): bool => $p['closed_at']->gte($start) && $p['closed_at']->lt($end))->values();
        $byDay = $positions->groupBy(fn (array $p): string => $p['closed_at']->timezone(self::TIMEZONE)->format('Y-m-d'));
        $sum = fn (Collection $list, string $key): float => round((float) $list->sum($key), 4);

        $days = [];
        for ($day = $start; $day->lt($end); $day = $day->addDay()) {
            $list = $byDay->get($day->format('Y-m-d'), collect());
            $pnl = $sum($list, 'net');
            $base = $equityAt($day->utc());
            $days[] = [
                'date' => $day->format('Y-m-d'), 'weekday' => $day->isoWeekday(), 'pnl' => $pnl, 'gross' => $sum($list, 'gross'), 'costs' => $sum($list, 'costs'),
                'pct' => $base > 0 && $list->isNotEmpty() ? round($pnl / $base * 100, 3) : null, 'positions' => $list->count(),
                'future' => $day->gt($now), 'before_start' => $day->endOfDay()->lt($startedAt),
            ];
        }

        $weeks = collect($days)->groupBy(fn (array $d): string => CarbonImmutable::parse($d['date'], self::TIMEZONE)->startOfWeek()->format('Y-m-d'))
            ->map(function (Collection $list) use ($equityAt, $sum): array {
                $pnl = $sum($list, 'pnl');
                $base = $equityAt(CarbonImmutable::parse($list->first()['date'], self::TIMEZONE)->utc());

                return ['from' => $list->first()['date'], 'to' => $list->last()['date'], 'pnl' => $pnl, 'gross' => $sum($list, 'gross'), 'costs' => $sum($list, 'costs'),
                    'pct' => $base > 0 && $list->sum('positions') > 0 ? round($pnl / $base * 100, 3) : null, 'positions' => (int) $list->sum('positions')];
            })->values();

        $total = $sum(collect($days), 'pnl');
        $base = $start->lt($startedAt) ? $startingBalance : $equityAt($start->utc());
        $wins = $positions->where('net', '>', 0);
        $up = $positions->where('gross', '>', 0);
        $down = $positions->where('gross', '<', 0);
        $best = $positions->sortByDesc('net')->first();
        $worst = $positions->sortBy('net')->first();
        $tradedDays = collect($days)->where('positions', '>', 0);

        return [
            'month' => $start->format('Y-m'),
            'first_month' => $startedAt->format('Y-m'),
            'current_month' => $now->format('Y-m'),
            'today' => $now->format('Y-m-d'),
            'total' => $total,
            'total_pct' => $base > 0 ? round($total / $base * 100, 3) : null,
            'start_equity' => round($base, 2),
            'gross' => $sum(collect($days), 'gross'),
            'costs' => $sum(collect($days), 'costs'),
            'profit' => $sum($up, 'gross'),
            'profit_positions' => $up->count(),
            'loss' => $sum($down, 'gross'),
            'loss_positions' => $down->count(),
            'open' => $open,
            'days' => $days,
            'weeks' => $weeks,
            'summary' => [
                'positions' => $positions->count(), 'wins' => $wins->count(), 'losses' => $positions->where('net', '<', 0)->count(),
                'win_rate' => $positions->isEmpty() ? null : round($wins->count() / $positions->count() * 100, 1),
                'avg' => $positions->isEmpty() ? null : round($total / $positions->count(), 4),
                'best' => $best === null ? null : ['symbol' => $best['symbol'], 'pnl' => round($best['net'], 4)],
                'worst' => $worst === null || $worst['net'] >= 0 ? null : ['symbol' => $worst['symbol'], 'pnl' => round($worst['net'], 4)],
                'days_up' => $tradedDays->where('pnl', '>', 0)->count(),
                'days_down' => $tradedDays->where('pnl', '<', 0)->count(),
            ],
        ];
    }
}
