<?php

namespace App\Console;

use App\Console\Commands\ReconcileSuperviellePayments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('supervielle:conciliar')->cron('*/20 * * * *')
            ->withoutOverlapping(60)->when(fn () => ReconcileSuperviellePayments::enabled());
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
