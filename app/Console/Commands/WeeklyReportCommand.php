<?php

namespace App\Console\Commands;

use App\Services\Notifications\WeeklyReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:weekly-report {--print : Tampilkan saja, tanpa mengirim ke Telegram}')]
#[Description('Laporan mingguan akun sistem (evaluasi 10 minggu): kirim ke Telegram, atau tampilkan untuk audit')]
class WeeklyReportCommand extends Command
{
    public function handle(WeeklyReport $report): int
    {
        if ($this->option('print')) {
            foreach (explode("\n", $report->plain()) as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        }

        $this->components->info('Laporan mingguan dikirim ke '.$report->send().' penerima.');

        return self::SUCCESS;
    }
}
