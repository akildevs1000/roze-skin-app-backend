<?php
namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule)
    {
        // $schedule
        //     ->command('track:shipments-test')
        //     ->everyMinute();

        $schedule
            ->command('app:insert-order-items')
            ->everyFiveMinutes();

        $schedule
            ->command('track:shipments')
            ->hourlyAt(15);

        // EMX parcels: records POD / RTO like track:shipments does for First
        // Flight. Half an hour apart so the two never run together. No
        // withoutOverlapping(): its mutex is a file-cache entry written by the
        // root scheduler; the command holds a PostgreSQL advisory lock instead.
        $schedule
            ->command('track:emx')
            ->hourlyAt(45);

        // $schedule
        //     ->command('cron:check')
        //     ->hourly();

        $schedule->command('logs:email-report')->dailyAt('08:00');
    }

    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
