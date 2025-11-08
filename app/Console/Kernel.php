<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Laravel\Lumen\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
   // protected $commands = [];

       protected $commands = [
    \App\Console\Commands\SyncAutoEvents::class,
    \App\Console\Commands\ReconcileStock::class,

    \App\Console\Commands\SyncFromOdoo::class,
    \App\Console\Commands\CheckSyncAlerts::class,
        

        ];

    protected function schedule(Schedule $schedule)
    {
        // Aquí puedes agregar tareas programadas si lo necesitas
        // HITO-3: Sincronizar LOCAL → ODOO (cada 1 minuto)
    $schedule->command('sync:auto-events')->everyMinute();

    // HITO-3: Reconciliar (cada 2 minutos)
    $schedule->command('stock:reconcile')->everyTwoMinutes();

    // HITO-4: Sincronizar ODOO → LOCAL (cada 1 minuto)
    $schedule->command('sync:from-odoo')->everyMinute();

    // HITO-4: Verificar alertas (cada minuto, solo si es horario crítico)
    $schedule->command('sync:check-alerts')->everyMinute();
     



    }
}
