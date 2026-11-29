<?php

namespace App\Console\Commands;

use App\Services\Notifications\TelegramNotifier;
use App\Services\Strategies\AccountAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:account-audit {--hours=24 : Jendela yang diperiksa} {--print : Tampilkan saja, tanpa Telegram}')]
#[Description('Audit harian akun strategi: waktu order, harga isi, stop dan target, dan aturan indikator diulang; Telegram hanya bila ada temuan')]
class AccountAuditCommand extends Command
{
    public function handle(AccountAudit $audit, TelegramNotifier $telegram): int
    {
        $result = $audit->run((int) $this->option('hours'));
        $lines = ['Audit akun strategi DEX, '.$this->option('hours').' jam terakhir: '.($result['issues'] === 0 ? 'tidak ada temuan' : "{$result['issues']} temuan")];
        foreach ($result['accounts'] as $account) {
            if ($account['opened'] + $account['closed'] + $account['open'] === 0) {
                continue;
            }
            $lines[] = "• {$account['key']}: buka {$account['opened']}, tutup {$account['closed']}, terbuka {$account['open']}".($account['issues'] === [] ? ' · ok' : ' · '.count($account['issues']).' temuan');
            foreach ($account['issues'] as $issue) {
                $lines[] = "  - {$issue}";
            }
        }

        if ($this->option('print') || $result['issues'] === 0) {
            foreach ($lines as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        }

        $sent = $telegram->accountAudit(e(implode("\n", array_slice($lines, 0, 60))));
        $this->components->info("{$result['issues']} temuan dikirim ke {$sent} penerima.");

        return self::SUCCESS;
    }
}
