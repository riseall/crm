<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // 1. Sync HRMS setiap hari jam 04:00 WIB
        $schedule->command('hrms:sync')
            ->timezone('Asia/Jakarta')
            ->dailyAt('04:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/hrms-sync.log'));

        // 2. Refresh Sellout: jam 06:40, 08:40, 10:40, 12:40 WIB
        $schedule->command('sellout:refresh-summary')
            ->timezone('Asia/Jakarta')
            ->cron('40 6-12/2 * * *')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/sellout-summary-refresh.log'));

        // 3. Kompilasi Stok (GPJ langsung dari EIS + AAM + KFTD + METD) & Snapshot: jam 09:00 dan 12:15 WIB
        $schedule->command('stock:refresh-summary')
            ->timezone('Asia/Jakarta')
            ->dailyAt('09:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/stock-refresh-summary.log'));

        $schedule->command('stock:refresh-summary')
            ->timezone('Asia/Jakarta')
            ->dailyAt('13.10')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/stock-refresh-summary.log'));
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
