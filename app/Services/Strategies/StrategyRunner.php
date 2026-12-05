<?php

namespace App\Services\Strategies;

use App\Models\BlockedSetup;
use App\Models\Candle;
use App\Models\StrategyAccount;
use App\Models\StrategyPosition;
use App\Models\StrategySnapshot;
use App\Models\Token;
use App\Services\MarketData\BenchmarkTokens;
use App\Services\Strategies\Rules\MartingaleLong;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One pass over the strategy accounts (config market.strategy_accounts), every 15 minutes after the candle cycle.
 *
 * Positions: each new closed 15m candle is checked for a limit fill (or its expiry, or the target trading first), the
 * stop (filled at the stop, or the open when the candle opened below it), the target, and martingale adds; then the time
 * limit, and the rule's own exit once the token's candle of the last closed hour is stored.
 *
 * Entries: once per token and closed hour, when the token's 1h candle of that hour is stored (and for a 4h close its 4h
 * candle), the token's liquidity is at least min_liquidity_usd, and the account has room. A token is decided at most an
 * hour late: candles of tokens outside the Market arrive in turns, and a stale one is left out rather than entered late.
 * Fills are at the token's live price while fresh, else the last 15m close.
 */
class StrategyRunner
{
    public function __construct(private StrategyBroker $broker, private BenchmarkTokens $benchmarks) {}

    public function ensureAccounts(): void
    {
        foreach ((array) config('market.strategy_accounts.strategies') as $key => $definition) {
            StrategyAccount::query()->firstOrCreate(['key' => $key], [
                'label' => $definition['label'],
                'kind' => $definition['kind'],
                'starting_balance' => (float) config('market.strategy_accounts.starting_balance'),
                'cash' => (float) config('market.strategy_accounts.starting_balance'),
                'started_at' => now(),
            ]);
        }
    }

    /**
     * @return array{exits: int, entries: int, decided: int}
     */
    public function run(?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $this->ensureAccounts();
        $hourEnd = intdiv($now, 3600) * 3600;
        $context = new StrategyContext($now, $hourEnd, $this->benchmarks);
        $accounts = StrategyAccount::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (StrategyAccount $account): bool => config("market.strategy_accounts.strategies.{$account->key}") !== null)
            ->keyBy('id');
        $strategies = $accounts->map(fn (StrategyAccount $account): Strategy => app(config("market.strategy_accounts.strategies.{$account->key}.class")));
        $result = ['exits' => 0, 'entries' => 0, 'decided' => 0];

        $positions = StrategyPosition::query()->whereIn('strategy_account_id', $accounts->keys())
            ->whereIn('status', [StrategyPosition::PENDING, StrategyPosition::OPEN])->with(['token', 'account'])->get();

        foreach ($positions as $position) {
            try {
                $result['exits'] += $this->follow($position, $strategies[$position->strategy_account_id], $context);
            } catch (Throwable $e) {
                report($e);
            }
            $context->forget($position->token_id);
        }

        // Token by token, so the candles one token loads serve every account deciding on it.
        $eligible = $this->eligibleTokens($hourEnd);
        $plan = [];
        foreach ($accounts as $id => $account) {
            if (! $this->due($strategies[$id], $context)) {
                continue;
            }
            foreach ($strategies[$id]->tokens($eligible, $context) as $token) {
                $plan[$token->id]['token'] = $token;
                $plan[$token->id]['accounts'][] = $id;
            }
        }

        foreach ($plan as $tokenId => ['token' => $token, 'accounts' => $ids]) {
            foreach ($ids as $id) {
                $account = $accounts[$id];
                $key = "strategy-accounts:{$account->key}:{$tokenId}";
                if ((int) Cache::get($key, 0) >= $hourEnd || ! $this->ready($token, $hourEnd, $context, $strategies[$id])) {
                    continue;
                }
                Cache::put($key, $hourEnd, now()->addDays(2));
                $result['decided']++;

                try {
                    $result['entries'] += $this->enter($account->refresh(), $strategies[$id], $token, $context);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $context->forget($tokenId);
        }

        return $result;
    }

    /**
     * Hourly equity of every account, for the drawdown.
     */
    public function snapshot(): int
    {
        $count = 0;
        foreach (StrategyAccount::query()->where('is_active', true)->get() as $account) {
            StrategySnapshot::query()->create(['strategy_account_id' => $account->id, 'equity' => $this->broker->equity($account), 'cash' => $account->cash, 'taken_at' => now()]);
            $count++;
        }

        return $count;
    }

    /**
     * @return int 1 when the position was (partly) sold, else 0.
     */
    private function follow(StrategyPosition $position, Strategy $strategy, StrategyContext $context): int
    {
        // A quarter is judged one cycle after it closed (audit 2 Dec 2026): GeckoTerminal's newest closed candle can still
        // be missing late trades when first fetched (NVDAc #110 reached its target in a high that only came later), and
        // the next candle sync fetches it again.
        $candles = Candle::query()->where('token_id', $position->token_id)->where('timeframe', '15m')
            ->where('open_time', '>', $position->checked_until)->where('open_time', '<=', $context->now - 1800)
            ->orderBy('open_time')->get(['open_time', 'open', 'high', 'low', 'close']);

        foreach ($candles as $candle) {
            $position->checked_until = (int) $candle->open_time;
            $end = (int) $candle->open_time + 900;

            if ($position->status === StrategyPosition::PENDING) {
                $state = $position->state;
                if (isset($state['expires_at']) && $candle->open_time >= $state['expires_at']) {
                    return $this->cancel($position, 'Order limit kedaluwarsa', (int) $candle->open_time);
                }
                if ($candle->low > $state['limit']) {
                    if (isset($state['cancel_price']) && $candle->high >= $state['cancel_price']) {
                        return $this->cancel($position, 'Target tersentuh sebelum order limit terisi', $end);
                    }

                    continue;
                }
                if (! $this->broker->fillLimit($position, min((float) $state['limit'], (float) $candle->open), (int) $candle->open_time)) {
                    return 0;
                }
                $position->checked_until = (int) $candle->open_time;
            }

            $stopped = $position->stop !== null && ! ($position->state['stop_at_close'] ?? false) && $candle->low <= $position->stop;

            if (($position->state['martingale'] ?? false) && ($add = MartingaleLong::nextAdd($position)) !== null && $candle->low <= $add['price']) {
                // Every add level the candle reached, in order; the new target counts from the next candle. A candle that
                // also reaches the stop (martingale_atr10) fills the levels above it on the way down first (5 Dec 2026).
                while ($add !== null && $candle->low <= $add['price'] && ($position->stop === null || $add['price'] > $position->stop)) {
                    if (! $this->broker->add($position, min($add['price'], (float) $candle->open), $add['notional'])) {
                        break;
                    }
                    MartingaleLong::afterAdd($position);
                    $add = MartingaleLong::nextAdd($position);
                }

                if (! $stopped) {
                    continue;
                }
            }

            // A stop judged at the rule's close only (state.stop_at_close, Supertrend) is left to its manage().
            if ($stopped) {
                $moved = $position->stop >= $position->entry_price - 1e-12 * $position->entry_price;
                $this->broker->close($position, 1.0, min((float) $position->stop, (float) $candle->open), $moved ? 'Stop (di harga masuk)' : 'Stop', $end);

                return 1;
            }

            if ($position->take_profit !== null && $candle->high >= $position->take_profit) {
                $this->broker->close($position, 1.0, max((float) $position->take_profit, (float) $candle->open), 'Target', $end);

                return 1;
            }
        }

        if ($position->status === StrategyPosition::PENDING) {
            $position->save();

            return 0;
        }

        $price = $this->broker->lastPrice($position->token, $position->entry_price);

        if ($strategy->maxHours() > 0 && $context->now - $position->opened_at->getTimestamp() >= $strategy->maxHours() * 3600) {
            $this->broker->close($position, 1.0, $price, 'Batas waktu');

            return 1;
        }

        $exit = null;
        // The rule's own exit once per closed hour: when the token's candles of that hour are in, or 45 minutes after it
        // for a token without trades that hour (re-reading the last stored candle gives the same answer as before).
        $managed = (int) ($position->state['managed_until'] ?? 0) >= $context->hourEnd;
        if (! $managed && ($this->ready($position->token, $context->hourEnd, $context, $strategy) || $context->now >= $context->hourEnd + 2700)) {
            $exit = $strategy->manage($position, $context);
            $position->state = [...$position->state, 'managed_until' => $context->hourEnd];
        }
        $position->save();

        if ($exit !== null) {
            $this->broker->close($position, $exit['fraction'], $price, $exit['reason']);

            return 1;
        }

        return 0;
    }

    private function cancel(StrategyPosition $position, string $reason, int $at): int
    {
        $position->update(['status' => StrategyPosition::CANCELLED, 'closed_at' => now()->setTimestamp($at), 'exit_reason' => $reason, 'checked_until' => $position->checked_until]);

        return 0;
    }

    private function enter(StrategyAccount $account, Strategy $strategy, Token $token, StrategyContext $context): int
    {
        $holding = StrategyPosition::query()->where('strategy_account_id', $account->id)
            ->whereIn('status', [StrategyPosition::PENDING, StrategyPosition::OPEN]);
        // One position per coin: another pool of the same token counts as the same coin (29 Nov 2026 audit: VVV twice).
        $held = Token::query()->whereIn('id', (clone $holding)->pluck('token_id'))->get(['id', 'chain_id', 'token_address']);
        if ($held->contains(fn (Token $other): bool => self::coin($other) === self::coin($token)) || $held->count() >= (int) config('market.strategy_accounts.max_positions')) {
            return 0;
        }

        $context->failedFilters = [];
        $entry = $strategy->entry($token, $context);
        if ($entry === null) {
            if ($context->failedFilters !== []) {
                $this->recordBlocked($account, $strategy, $token, $context);
            }

            return 0;
        }

        $onceKey = $entry['state']['once_key'] ?? null;
        if ($onceKey !== null && StrategyPosition::query()->where('strategy_account_id', $account->id)->where('token_id', $token->id)->where('state->once_key', $onceKey)->exists()) {
            return 0;
        }

        $price = $this->broker->lastPrice($token, 0.0);
        $lastQuarter = intdiv($context->now, 900) * 900 - 900;

        return $this->broker->open($account, $token, $entry, $price, $this->broker->equity($account), $lastQuarter) === null ? 0 : 1;
    }

    /**
     * A blocked setup was asked with the BTC filters bypassed, so its reason still claims them ("BTC di atas SMA50");
     * the claims are dropped, the failed filters are in `reasons`.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function withoutFilterClaims(array $entry): array
    {
        if (isset($entry['reason']) && is_string($entry['reason'])) {
            $entry['reason'] = str_replace([', BTC di atas SMA50', ', BTC di atas EMA200 4 jam', ', SMA50 BTC naik'], '', $entry['reason']);
        }

        return $entry;
    }

    /**
     * A setup a BTC filter held back: asked again with the filters passing, and kept with the filters that blocked it
     * and the plan (stop, target), so the review can tell what the filter saved or cost (owner, 29 Nov 2026).
     */
    private function recordBlocked(StrategyAccount $account, Strategy $strategy, Token $token, StrategyContext $context): void
    {
        $reasons = array_values(array_unique($context->failedFilters));
        $setup = rescue(fn (): ?array => $strategy->entry($token, $context->withoutFilters()));
        if ($setup === null) {
            return;
        }

        BlockedSetup::query()->create([
            'strategy_account_id' => $account->id,
            'token_id' => $token->id,
            'price' => $this->broker->lastPrice($token, 0.0) ?: null,
            'reasons' => $reasons,
            'entry' => self::withoutFilterClaims(['side' => 'long', ...array_intersect_key($setup, array_flip(['reason', 'stop', 'stop_pct', 'take_profit', 'take_profit_pct', 'take_profit_r', 'limit']))]),
            'blocked_at' => now(),
        ]);
    }

    /**
     * Whether the rule decides at this hour: every hour for '1h' rules, at the UTC day's close for '1d' ones.
     */
    private function due(Strategy $strategy, StrategyContext $context): bool
    {
        return $strategy->timeframe() === '1h' || $context->dayClosed();
    }

    /**
     * Whether the token's candles of the hour that just closed are stored: its 1h candle, and its 4h (or 1d) candle when
     * that hour also closed one.
     */
    private function ready(Token $token, int $hourEnd, StrategyContext $context, Strategy $strategy): bool
    {
        $needed = ['1h' => $hourEnd - 3600];
        if ($context->fourHourClosed()) {
            $needed['4h'] = $hourEnd - 14400;
        }
        if ($strategy->timeframe() === '1d') {
            $needed = $context->dayClosed() ? ['1d' => $hourEnd - 86400] : $needed;
        }

        foreach ($needed as $timeframe => $openTime) {
            if (! Candle::query()->where('token_id', $token->id)->where('timeframe', $timeframe)->where('open_time', $openTime)->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tokens with a 1h candle of the hour that just closed and at least min_liquidity_usd of liquidity; benchmarks are
     * left out (only the trend and benchmark accounts trade them). A coin traded in several pools is decided in its
     * most liquid pool only, so it is never held twice (29 Nov 2026 audit); when that pool has no fresh candle, the
     * coin waits rather than switching pools.
     *
     * @return list<Token>
     */
    private function eligibleTokens(int $hourEnd): array
    {
        $fresh = Candle::query()->where('timeframe', '1h')->where('open_time', $hourEnd - 3600)->pluck('token_id');
        $benchmarks = collect($this->benchmarks->names())->map(fn (string $name): ?int => $this->benchmarks->find($name)?->id)->filter();

        /** @var Collection<int, Token> $tokens */
        // Market tokens only (29 Nov 2026 audit): a token taken off the Market keeps its candles while a position is
        // open, but late and patchy (HYPE, ARK), so the martingale must not start new rounds on it.
        $tokens = Token::query()->whereIn('id', $fresh)->whereNotIn('id', $benchmarks)->where('is_active', true)
            ->where('liquidity_usd', '>=', (float) config('market.strategy_accounts.min_liquidity_usd'))
            ->orderBy('id')->get();

        $pools = Token::query()->whereIn('token_address', $tokens->pluck('token_address')->unique())->whereNotIn('id', $benchmarks)
            ->get(['id', 'chain_id', 'token_address', 'liquidity_usd']);
        $best = $pools->groupBy(fn (Token $pool): string => self::coin($pool))
            ->map(fn (Collection $group): int => $group->sortByDesc('liquidity_usd')->first()->id);

        return $tokens->filter(fn (Token $token): bool => ($best[self::coin($token)] ?? $token->id) === $token->id)->values()->all();
    }

    /**
     * The coin a pool trades: its chain and token address (EVM addresses compared without case; Solana's are
     * case-sensitive).
     */
    private static function coin(Token $token): string
    {
        $address = (string) $token->token_address;

        return $token->chain_id.':'.(str_starts_with($address, '0x') ? strtolower($address) : $address);
    }
}
