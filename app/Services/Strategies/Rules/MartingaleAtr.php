<?php

namespace App\Services\Strategies\Rules;

use App\Models\Token;
use App\Services\Strategies\Indicators;
use App\Services\Strategies\StrategyContext;

/**
 * martingale_long's shadow (owner, 5 Dec 2026): the same rounds (config market.strategy_accounts.martingale), but only on
 * tokens whose daily ATR(14) is at most max_atr_pct of the price, and every round is sold at stop_pct below its first
 * price. The 2% x 8 ladder only reaches 16% down while many Market tokens move 15-25% a day. The replay of 24 Oct - 5
 * Dec (all of it a falling market) gave -0.7% median over 15 start dates against -10.5% for martingale_long, so this
 * is a forward test of whether the filter cuts the loss, not a rule that was found to profit.
 */
class MartingaleAtr extends MartingaleLong
{
    /**
     * The most liquid eligible tokens among those calm enough for the ladder.
     */
    public function tokens(array $eligible, StrategyContext $context): array
    {
        $max = (float) config('market.strategy_accounts.martingale_atr.max_atr_pct');
        $calm = array_filter($eligible, function (Token $token) use ($context, $max): bool {
            $atr = self::atrPct($token, $context);

            return $atr !== null && $atr <= $max;
        });

        return parent::tokens(array_values($calm), $context);
    }

    public function entry(Token $token, StrategyContext $context): ?array
    {
        $entry = parent::entry($token, $context);
        $stop = (float) config('market.strategy_accounts.martingale_atr.stop_pct');

        return $entry === null ? null : [
            ...$entry,
            'reason' => sprintf('Martingale ATR: order pertama, stop %s%% di bawah harga pertama', rtrim(rtrim(number_format($stop * 100, 1, ',', ''), '0'), ',')),
            'stop_pct' => $stop,
        ];
    }

    /**
     * Daily ATR(14) as a percentage of the last close, from the 15 days closed by the decision hour (as the entry
     * snapshot's atr_pct); null with less history.
     */
    public static function atrPct(Token $token, StrategyContext $context): ?float
    {
        $days = $context->bars($token->id, '1d', 15);
        $count = count($days->c);
        if ($count < 15 || $days->c[$count - 1] <= 0) {
            return null;
        }

        $atr = Indicators::atr($days->h, $days->l, $days->c)[14] ?? null;

        return $atr === null ? null : $atr / $days->c[$count - 1] * 100;
    }
}
