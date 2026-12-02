<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Audit 2 Dec 2026: a martingale add wrote the cash of the account as it was loaded at the start of the run, so the
 * proceeds of a round closed earlier in the same run were lost (martingale_long: 305.10 USD short). The cash is set
 * back to the starting balance less what the open positions cost plus what the closed ones made, which every other
 * strategy account matched to the cent. The hourly snapshots before this keep the error.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (DB::table('strategy_accounts')->lockForUpdate()->get() as $account) {
                $positions = DB::table('strategy_positions')->where('strategy_account_id', $account->id);
                $expected = (float) $account->starting_balance
                    - (float) (clone $positions)->where('status', 'open')->sum('cost_basis')
                    + (float) (clone $positions)->where('status', 'closed')->sum('net_pnl');

                if (abs($expected - (float) $account->cash) > 0.005) {
                    Log::warning('Kas akun strategi dipulihkan', ['account' => $account->key, 'cash' => (float) $account->cash, 'restored' => $expected]);
                    DB::table('strategy_accounts')->where('id', $account->id)->update(['cash' => $expected, 'updated_at' => now()]);
                }
            }
        });
    }
};
