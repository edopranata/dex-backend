<?php

namespace App\Services\Trading;

use App\Enums\OrderSide;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SignalStatus;
use App\Models\Order;
use App\Models\OrderFillEvidence;
use App\Models\Position;
use App\Models\Signal;
use App\Models\Token;
use App\Models\User;
use App\Services\MarketData\CheckedPrice;
use App\Services\MarketData\PriceCrossCheck;
use App\Services\MarketData\PriceService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paper trading against real DEX prices with swap fees and liquidity-based slippage.
 */
class TradingService
{
    /**
     * Quantities below this are treated as an empty position.
     */
    private const DUST = 1e-12;

    private const DUST_OF_SALE = 1e-9;

    public function __construct(private PriceService $prices, private PriceCrossCheck $crossCheck) {}

    /**
     * Place an order. Market orders fill immediately; the rest wait for their trigger price.
     * A buy may carry a take profit and/or stop loss: once it fills, both are placed for the
     * filled quantity as a one-cancels-the-other pair (like TP/SL on Binance or Bybit).
     *
     * @param  array{side: string, type: string, amount_usd?: float|null, quantity?: float|null, trigger_price?: float|null, take_profit_price?: float|null, stop_loss_price?: float|null, exit_plan?: string|null, note?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function place(User $user, Token $token, array $data, ?Signal $signal = null): Order
    {
        $side = OrderSide::from($data['side']);
        $type = OrderType::from($data['type']);
        $takeProfit = $side === OrderSide::Buy ? ($data['take_profit_price'] ?? null) : null;
        $stopLoss = $side === OrderSide::Buy ? ($data['stop_loss_price'] ?? null) : null;

        if ($takeProfit !== null || $stopLoss !== null) {
            $this->validateExits($token, $type, $data, $takeProfit, $stopLoss);
        }

        if ($side === OrderSide::Sell && $this->positionQuantity($user, $token) <= self::DUST) {
            throw ValidationException::withMessages(['quantity' => "Anda tidak memiliki {$token->symbol}."]);
        }

        if ($side === OrderSide::Buy && $type === OrderType::Market && $user->balance_usd < (float) $data['amount_usd']) {
            throw ValidationException::withMessages(['amount_usd' => 'Saldo USD tidak cukup.']);
        }

        // A token outside the Market gets no prices, so an order on it could never fill or would fill on an old price.
        $order = $token->withMembershipLock(function () use ($user, $token, $signal, $side, $type, $takeProfit, $stopLoss, $data): Order {
            if (! $token->isInMarket()) {
                throw ValidationException::withMessages(['token_id' => "{$token->symbol} tidak lagi ada di Market, jadi order tidak bisa dibuat."]);
            }

            return $user->orders()->create([
                'token_id' => $token->id,
                'signal_id' => $signal?->id,
                'side' => $side,
                'type' => $type,
                'status' => OrderStatus::Pending,
                'amount_usd' => $side === OrderSide::Buy ? $data['amount_usd'] : null,
                'quantity' => $side === OrderSide::Sell ? $data['quantity'] : null,
                'trigger_price' => $type === OrderType::Market ? null : $data['trigger_price'],
                'take_profit_price' => $takeProfit,
                'stop_loss_price' => $stopLoss,
                'exit_plan' => $side === OrderSide::Buy ? ($data['exit_plan'] ?? null) : null,
                'note' => $data['note'] ?? null,
            ]);
        });

        // A limit buy at or above the current price is marketable: fill it now, like an exchange would.
        if ($type === OrderType::Limit && $token->price_usd !== null && $type->isTriggered($side, (float) $order->trigger_price, $token->price_usd)) {
            $check = $this->crossCheck->priceToActOn($token, waitWhenBusy: false);

            if ($check !== null && $type->isTriggered($side, (float) $order->trigger_price, $check->price)) {
                $this->execute($order, $check->price, $check);
            }
        }

        if ($type === OrderType::Market) {
            $this->prices->ensureFresh($token);
            $check = $token->price_usd === null ? null : $this->crossCheck->priceToActOn($token, waitWhenBusy: false);

            if ($check === null) {
                $this->reject($order, $token->price_usd === null
                    ? 'Harga tidak tersedia.'
                    : 'Harga belum bisa dicek ke GeckoTerminal (pool ini memakai quote selain token utama). Coba lagi sebentar.');
            } else {
                $this->execute($order, $check->price, $check);
            }
        }

        return $order->refresh();
    }

    /**
     * Fill an order at the given market price inside a transaction with row locks.
     *
     * @param  CheckedPrice|null  $check  What the price was checked against, kept in the fill evidence.
     */
    public function execute(Order $order, float $marketPrice, ?CheckedPrice $check = null): Order
    {
        return DB::transaction(function () use ($order, $marketPrice, $check): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->status !== OrderStatus::Pending) {
                return $order;
            }

            $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
            $token = $order->token;
            $position = Position::query()->lockForUpdate()->firstOrCreate(
                ['user_id' => $user->id, 'token_id' => $token->id],
                ['quantity' => 0, 'avg_price' => 0, 'realized_pnl' => 0],
            );

            if ($order->side === OrderSide::Buy) {
                $this->fillBuy($order, $user, $position, $token, $marketPrice);
                $this->placeExits($order);
            } else {
                $this->fillSell($order, $user, $position, $token, $marketPrice);
                $this->afterExitFill($order);
            }

            $this->recordEvidence($order, $token, $marketPrice, $check);

            return $order;
        });
    }

    public function cancel(Order $order): Order
    {
        if ($order->status === OrderStatus::Pending) {
            $order->update(['status' => OrderStatus::Cancelled]);
        }

        return $order;
    }

    /**
     * Fill every pending order whose trigger condition is met at the current price.
     *
     * @param  Collection<int, Token>  $tokens
     */
    public function matchPendingOrders(Collection $tokens): int
    {
        $filled = 0;
        $pricedTokens = $tokens->filter(fn (Token $token): bool => $token->price_usd !== null)->keyBy('id');
        /** @var array<int, CheckedPrice|false> $checks One cross-check per token per run; false means wait. */
        $checks = [];

        Order::query()
            ->where('status', OrderStatus::Pending)
            ->whereIn('token_id', $pricedTokens->keys())
            ->with('token')
            ->orderBy('id')
            ->each(function (Order $order) use ($pricedTokens, &$filled, &$checks): void {
                $token = $pricedTokens[$order->token_id];
                $price = $token->price_usd;
                $confirming = $token->confirmingPrice();

                // Both checks in a row have to agree, so a single stray price cannot fill an order.
                if ($confirming === null
                    || ! $order->type->isTriggered($order->side, (float) $order->trigger_price, $confirming)
                    || ! $order->type->isTriggered($order->side, (float) $order->trigger_price, $price)) {
                    return;
                }

                // The feed can repeat one stray price, so the level is checked against GeckoTerminal too.
                $check = $checks[$token->id] ??= $this->crossCheck->priceToActOn($token) ?? false;

                if ($check !== false && $order->type->isTriggered($order->side, (float) $order->trigger_price, $check->price)) {
                    $this->execute($order, $check->price, $check);
                    $filled++;
                }
            });

        return $filled;
    }

    /**
     * Buy into a signal (market, or limit at the top of its entry zone). Once the buy fills, the
     * position is managed like the signal tracker does: a stop loss for everything, a third sold at
     * each target, and the stop moved to the entry price after the first target.
     *
     * @return list<Order> The buy first, then any exit orders already placed.
     *
     * @throws ValidationException
     */
    public function followSignal(User $user, Signal $signal, float $amountUsd, bool $limit = false): array
    {
        $token = $signal->token;

        if (! $signal->status->isOpen()) {
            throw ValidationException::withMessages(['signal' => 'Sinyal ini sudah ditutup.']);
        }

        $this->prices->ensureFresh($token);

        if ($token->price_usd !== null && $token->price_usd <= $signal->stop_loss) {
            throw ValidationException::withMessages(['signal' => 'Harga sudah di bawah stop loss sinyal.']);
        }

        if ($user->balance_usd < $amountUsd) {
            throw ValidationException::withMessages(['amount_usd' => 'Saldo USD tidak cukup.']);
        }

        $buy = $this->place($user, $token, [
            'side' => 'buy',
            'type' => $limit ? 'limit' : 'market',
            'amount_usd' => $amountUsd,
            'trigger_price' => $limit ? $signal->entry_high : null,
            'exit_plan' => 'signal',
            'note' => "Ikuti sinyal #{$signal->id}",
        ], $signal);

        if (in_array($buy->status, [OrderStatus::Rejected, OrderStatus::Cancelled], true)) {
            throw ValidationException::withMessages(['amount_usd' => $buy->note ?? 'Order beli gagal.']);
        }

        return [$buy, ...Order::query()->where('parent_id', $buy->id)->orderBy('id')->get()->all()];
    }

    /**
     * A closed signal no longer has an entry: cancel limit buys still waiting for it.
     */
    public function cancelPendingSignalBuys(Signal $signal): int
    {
        return Order::query()
            ->where('signal_id', $signal->id)
            ->where('side', OrderSide::Buy)
            ->where('exit_plan', 'signal')
            ->where('status', OrderStatus::Pending)
            ->update(['status' => OrderStatus::Cancelled, 'note' => "Dibatalkan otomatis: sinyal #{$signal->id} sudah ditutup."]);
    }

    /**
     * An auto-follow account mirrors its signals, so once a signal closes, whatever its lot still holds is
     * sold at market and the lot's waiting exits are cancelled. Without this a lot outlives its signal, keeps
     * one of the account's few position slots, and keeps its token in the Market. People decide for themselves.
     * A lot whose token has no fresh price waits for the next run.
     *
     * @return int Lots closed.
     */
    public function closeFinishedSignalLots(): int
    {
        $parentIds = Order::query()
            ->where('side', OrderSide::Sell)
            ->where('status', OrderStatus::Pending)
            ->whereNotNull('parent_id')
            ->whereHas('user', fn ($query) => $query->where('is_system', true))
            ->whereHas('signal', fn ($query) => $query->whereNotIn('status', [SignalStatus::Pending, SignalStatus::Active]))
            ->distinct()
            ->pluck('parent_id');

        $closed = 0;

        Order::query()
            ->whereIn('id', $parentIds)
            ->where('exit_plan', 'signal')
            ->where('status', OrderStatus::Filled)
            ->with(['token', 'signal'])
            ->orderBy('id')
            ->each(function (Order $buy) use (&$closed): void {
                if ($this->closeLot($buy)) {
                    $closed++;
                }
            });

        return $closed;
    }

    private function closeLot(Order $buy): bool
    {
        $token = $buy->token;

        if ($token->isPriceStale((int) config('market.simulator.max_price_age_seconds'))) {
            return false;
        }

        $exits = fn () => Order::query()->where('parent_id', $buy->id)->where('status', OrderStatus::Pending);
        $stop = $exits()->where('type', OrderType::StopLoss)->first();
        // The stop covers everything the lot still holds; it is resized after each target.
        $remaining = $stop !== null ? (float) $stop->quantity : (float) $exits()->where('type', OrderType::TakeProfit)->sum('quantity');
        $signal = $buy->signal;
        $reason = match ($signal->status) {
            SignalStatus::Expired => 'kedaluwarsa',
            SignalStatus::StopLoss => 'kena stop loss',
            SignalStatus::TakeProfit => 'take profit',
            SignalStatus::Invalidated => 'batal sebelum entry',
            SignalStatus::Downgraded => 'analisa tidak lagi Buy',
            default => $signal->status->value,
        };

        if ($remaining <= self::DUST) {
            $exits()->update(['status' => OrderStatus::Cancelled, 'note' => "Dibatalkan otomatis: sinyal #{$signal->id} sudah selesai."]);

            return true;
        }

        // Null only for a pool with a minor quote that GeckoTerminal cannot price right now: the lot waits for a later
        // run rather than sell at a DEX Screener price that may be 3-5% off the candles (TAC/SPX, 26 Nov 2026).
        $check = $this->crossCheck->priceToActOn($token, waitWhenBusy: false);

        if ($check === null) {
            return false;
        }

        $sell = Order::query()->create([
            'user_id' => $buy->user_id,
            'token_id' => $buy->token_id,
            'signal_id' => $signal->id,
            'parent_id' => $buy->id,
            'side' => OrderSide::Sell,
            'type' => OrderType::Market,
            'status' => OrderStatus::Pending,
            'quantity' => $remaining,
            'note' => "Ditutup otomatis: sinyal #{$signal->id} sudah selesai ({$reason}).",
        ]);

        // Filling it cancels the lot's other exits, like any exit of a plan that ends the lot.
        $this->execute($sell, $check->price, $check);

        $exits()->update(['status' => OrderStatus::Cancelled, 'note' => "Dibatalkan otomatis: sinyal #{$signal->id} sudah selesai."]);

        return true;
    }

    /**
     * Sell every holding of a token at market, for every account (people and auto-follow), once its analysis turns to
     * Sell, Strong Sell or Avoid (owner's rule, 12 Nov 2026). Waiting orders on the token are cancelled first, so no
     * stop, target or buy fires afterwards. Signals are not touched: their v6 results keep the original exits, and the
     * accounts show the effect of this rule. A token without a fresh price waits for the next analysis.
     *
     * @return list<array{user: User, quantity: float, price: float, pnl: float}> One row per account sold.
     */
    public function closeHoldingsOnSell(Token $token, string $reason): array
    {
        if ($token->isPriceStale((int) config('market.simulator.max_price_age_seconds'))) {
            return [];
        }

        $holdings = Position::query()->where('token_id', $token->id)->where('quantity', '>', self::DUST)->with('user')->get();

        if ($holdings->isEmpty()) {
            return [];
        }

        // One checked price for every account. Without GeckoTerminal's check the sale waits one analysis cycle, so a
        // feed far off the candles cannot set the price (FLOAT 12 Nov: sold 9% above the candles, unchecked); after
        // that it goes ahead on the feed rather than keep a falling token.
        $check = $this->crossCheck->priceToActOn($token);
        $waitingSince = Cache::get("close-on-sell:waiting:{$token->id}");

        if (($check === null || $check->source === CheckedPrice::UNCHECKED) && ($waitingSince === null || now()->timestamp - $waitingSince < 14 * 60)) {
            Cache::add("close-on-sell:waiting:{$token->id}", now()->timestamp, now()->addHour());

            return [];
        }

        Cache::forget("close-on-sell:waiting:{$token->id}");
        $closed = [];

        $holdings->each(function (Position $position) use ($token, $reason, $check, &$closed): void {
            Order::query()->where('user_id', $position->user_id)->where('token_id', $token->id)->where('status', OrderStatus::Pending)
                ->update(['status' => OrderStatus::Cancelled, 'note' => "Dibatalkan otomatis: {$reason}"]);

            $sell = Order::query()->create([
                'user_id' => $position->user_id,
                'token_id' => $token->id,
                'side' => OrderSide::Sell,
                'type' => OrderType::Market,
                'status' => OrderStatus::Pending,
                'quantity' => (float) $position->quantity,
                'note' => "Ditutup otomatis: {$reason}",
            ]);

            $sell = $this->execute($sell, $check?->price ?? (float) $token->price_usd, $check);

            if ($sell->status === OrderStatus::Filled) {
                $closed[] = ['user' => $position->user, 'quantity' => (float) $sell->filled_quantity, 'price' => (float) $sell->filled_price, 'pnl' => (float) $sell->realized_pnl];
            }
        });

        return $closed;
    }

    /**
     * Wipe positions and orders and restore the starting balance.
     */
    public function reset(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->orders()->delete();
            $user->positions()->delete();
            User::query()->whereKey($user->id)->update(['balance_usd' => config('market.simulator.starting_balance')]);
            $user->refresh();
        });
    }

    /**
     * Price impact for a swap of the given USD size, using the constant product formula
     * against the quote side of the pool (roughly half the reported liquidity).
     */
    public static function priceImpact(float $tradeUsd, ?float $liquidityUsd): float
    {
        if (! $liquidityUsd || $liquidityUsd <= 0) {
            return 0.0;
        }

        $reserve = $liquidityUsd / 2;

        return $tradeUsd / ($reserve + $tradeUsd);
    }

    private function fillBuy(Order $order, User $user, Position $position, Token $token, float $marketPrice): void
    {
        $amount = (float) $order->amount_usd;

        if ($user->balance_usd + self::DUST < $amount) {
            $this->reject($order, 'Saldo USD tidak cukup saat order dieksekusi.');

            return;
        }

        $fee = $amount * config('market.simulator.fee_rate') + $user->gasPerSwapUsd($token);
        $impact = self::priceImpact($amount - $fee, $token->liquidity_usd);
        $fillPrice = $marketPrice / (1 - $impact);
        $quantity = ($amount - $fee) / $fillPrice;

        $newQuantity = $position->quantity + $quantity;
        $position->update([
            'avg_price' => ($position->quantity * $position->avg_price + $amount) / $newQuantity,
            'quantity' => $newQuantity,
        ]);

        $user->update(['balance_usd' => $user->balance_usd - $amount]);

        $order->update([
            'status' => OrderStatus::Filled,
            'filled_price' => $fillPrice,
            'filled_quantity' => $quantity,
            'total_usd' => $amount,
            'fee_usd' => $fee,
            'slippage_pct' => $impact * 100,
            'filled_at' => now(),
        ]);
    }

    private function fillSell(Order $order, User $user, Position $position, Token $token, float $marketPrice): void
    {
        $quantity = min((float) $order->quantity, $position->quantity);

        if ($quantity <= self::DUST) {
            $this->reject($order, 'Posisi sudah kosong.');

            return;
        }

        $gross = $quantity * $marketPrice;
        $impact = self::priceImpact($gross, $token->liquidity_usd);
        $fillPrice = $marketPrice * (1 - $impact);
        $proceeds = $quantity * $fillPrice;
        $fee = $proceeds * config('market.simulator.fee_rate') + $user->gasPerSwapUsd($token);
        $net = $proceeds - $fee;
        $pnl = $net - $quantity * $position->avg_price;

        $remaining = $position->quantity - $quantity;
        // Thirds of a position do not add up exactly. What rounding leaves is tiny next to the sale itself,
        // whatever the token's scale, and must not keep the position open and take up a slot.
        $closed = $remaining <= max(self::DUST, $quantity * self::DUST_OF_SALE);
        $position->update([
            'quantity' => $closed ? 0 : $remaining,
            'avg_price' => $closed ? 0 : $position->avg_price,
            'realized_pnl' => $position->realized_pnl + $pnl,
        ]);

        $user->update(['balance_usd' => $user->balance_usd + $net]);

        $order->update([
            'status' => OrderStatus::Filled,
            'filled_price' => $fillPrice,
            'filled_quantity' => $quantity,
            'total_usd' => $net,
            'fee_usd' => $fee,
            'slippage_pct' => $impact * 100,
            'realized_pnl' => $pnl,
            'filled_at' => now(),
        ]);

        if ($closed) {
            $user->orders()
                ->where('token_id', $token->id)
                ->where('side', OrderSide::Sell)
                ->where('status', OrderStatus::Pending)
                ->update(['status' => OrderStatus::Cancelled, 'note' => 'Dibatalkan otomatis: posisi sudah ditutup.']);
        }
    }

    /**
     * The stop loss must sit below and the take profit above the price the buy is expected to fill at.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function validateExits(Token $token, OrderType $type, array $data, ?float $takeProfit, ?float $stopLoss): void
    {
        if ($type === OrderType::Market) {
            $this->prices->ensureFresh($token);
        }

        $reference = $type === OrderType::Market ? $token->price_usd : (float) ($data['trigger_price'] ?? 0);
        $label = $type === OrderType::Market ? 'harga sekarang' : 'harga limit';

        if (! $reference) {
            return;
        }

        if ($stopLoss !== null && $stopLoss >= $reference) {
            throw ValidationException::withMessages(['stop_loss_price' => "Stop loss harus di bawah {$label}."]);
        }

        if ($takeProfit !== null && $takeProfit <= $reference) {
            throw ValidationException::withMessages(['take_profit_price' => "Take profit harus di atas {$label}."]);
        }
    }

    /**
     * After a buy with TP/SL fills, protect exactly the bought quantity.
     */
    private function placeExits(Order $order): void
    {
        if ($order->status !== OrderStatus::Filled) {
            return;
        }

        if ($order->exit_plan === 'signal' && $order->signal !== null) {
            $this->placeSignalExits($order, $order->signal);

            return;
        }

        if ($order->take_profit_price === null && $order->stop_loss_price === null) {
            return;
        }

        $exits = array_filter([
            OrderType::TakeProfit->value => $order->take_profit_price,
            OrderType::StopLoss->value => $order->stop_loss_price,
        ]);

        foreach ($exits as $type => $price) {
            Order::create([
                'user_id' => $order->user_id,
                'token_id' => $order->token_id,
                'signal_id' => $order->signal_id,
                'parent_id' => $order->id,
                'side' => OrderSide::Sell,
                'type' => $type,
                'status' => OrderStatus::Pending,
                'quantity' => $order->filled_quantity,
                'trigger_price' => $price,
                'note' => ($type === OrderType::StopLoss->value ? 'SL' : 'TP')." untuk order beli #{$order->id}",
            ]);
        }
    }

    /**
     * Stop loss for the whole filled quantity and a third of it at each of the signal's targets, or at the R multiples
     * of the account's own `tp_r` (User::AUTO_FOLLOW_ACCOUNTS), measured from its fill to the signal's stop.
     */
    private function placeSignalExits(Order $order, Signal $signal): void
    {
        $exits = [[OrderType::StopLoss, $signal->stop_loss, $order->filled_quantity, "SL sinyal #{$signal->id} (order #{$order->id})"]];
        $targets = $signal->takeProfits();
        $multiples = $order->user?->autoFollowDefinition()['tp_r'] ?? null;
        $fill = (float) $order->filled_price;

        if ($multiples !== null && $fill > (float) $signal->stop_loss) {
            $targets = array_map(fn (float $r): float => $fill + $r * ($fill - (float) $signal->stop_loss), $multiples);
        }

        foreach ($targets as $index => $target) {
            $exits[] = [OrderType::TakeProfit, $target, $order->filled_quantity / 3, 'TP'.($index + 1)." sinyal #{$signal->id} (order #{$order->id})"];
        }

        foreach ($exits as [$type, $price, $quantity, $note]) {
            Order::create([
                'user_id' => $order->user_id,
                'token_id' => $order->token_id,
                'signal_id' => $signal->id,
                'parent_id' => $order->id,
                'side' => OrderSide::Sell,
                'type' => $type,
                'status' => OrderStatus::Pending,
                'quantity' => $quantity,
                'trigger_price' => $price,
                'note' => $note,
            ]);
        }
    }

    /**
     * After an exit of a buy fills. A plain TP/SL pair is one-cancels-the-other. A signal plan keeps
     * its remaining targets and moves the stop to the entry price for the quantity still held.
     */
    private function afterExitFill(Order $order): void
    {
        if ($order->parent_id === null || $order->status !== OrderStatus::Filled) {
            return;
        }

        $parent = Order::query()->find($order->parent_id);
        $pending = fn () => Order::query()->where('parent_id', $order->parent_id)->whereKeyNot($order->id)->where('status', OrderStatus::Pending);

        if ($parent?->exit_plan === 'signal' && $order->type === OrderType::TakeProfit) {
            $remaining = (float) $pending()->where('type', OrderType::TakeProfit)->sum('quantity');
            $stop = $pending()->where('type', OrderType::StopLoss)->first();

            if ($remaining <= self::DUST) {
                $stop?->update(['status' => OrderStatus::Cancelled, 'note' => 'Dibatalkan otomatis: semua target tercapai.']);
            } else {
                $stop?->update([
                    'trigger_price' => max((float) $stop->trigger_price, (float) $parent->filled_price),
                    'quantity' => $remaining,
                    'note' => "SL dipindah ke harga entry (breakeven) setelah #{$order->id} terisi.",
                ]);
            }

            return;
        }

        $pending()->update(['status' => OrderStatus::Cancelled, 'note' => "Dibatalkan otomatis (OCO): pasangannya #{$order->id} sudah terisi."]);
    }

    private function recordEvidence(Order $order, Token $token, float $marketPrice, ?CheckedPrice $check): void
    {
        if ($order->status !== OrderStatus::Filled) {
            return;
        }

        OrderFillEvidence::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'token_id' => $token->id,
            'side' => $order->side->value,
            'type' => $order->type->value,
            'source' => $check?->source ?? CheckedPrice::FEED,
            'pair_address' => $token->pair_address,
            'trigger_price' => $order->trigger_price,
            'market_price' => $marketPrice,
            'checked_price' => $check?->reference,
            'filled_price' => $order->filled_price,
            'price_at' => $token->price_updated_at,
            'previous_price' => $token->previous_price_usd,
            'previous_price_at' => $token->previous_price_at,
            'liquidity_usd' => $token->liquidity_usd,
            'created_at' => now(),
        ]);
    }

    private function reject(Order $order, string $reason): void
    {
        $order->update(['status' => OrderStatus::Rejected, 'note' => $reason]);
    }

    private function positionQuantity(User $user, Token $token): float
    {
        return (float) $user->positions()->where('token_id', $token->id)->value('quantity');
    }
}
