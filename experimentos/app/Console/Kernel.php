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
        // Datos de las estaciones ICC (pestana Clima de los ensayos).
        $schedule->command('clima:sincronizar-icc --dias=3')->hourlyAt(10)->withoutOverlapping();
        $schedule->command('laboratorio:sincronizar')->everyFifteenMinutes()->withoutOverlapping();
        // Usuarios del portal con el modulo Experimentos (para asignar formularios, proyectos y ensayos).
        $schedule->command('experimentos:sincronizar-usuarios')->everyTenMinutes()->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
