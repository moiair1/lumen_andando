<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class CheckSyncAlerts extends Command
{
    protected $signature = 'sync:check-alerts';
    protected $description = 'Verifica alertas de sincronización (solo horario de trabajo)';

    private $horarios_criticos = [
        'lunes' => ['09:00', '13:00', '16:00', '21:00'],
        'martes' => ['09:00', '13:00', '16:00', '21:00'],
        'miercoles' => ['09:00', '13:00', '16:00', '21:00'],
        'jueves' => ['09:00', '13:00', '16:00', '21:00'],
        'viernes' => ['09:00', '13:00', '16:00', '21:00'],
        'sabado' => ['09:00', '13:00', '16:00', '21:00'],
        'domingo' => [], // NO trabajan
    ];

    public function handle()
    {
        // Verificar si es horario de trabajo
        if (!$this->esHorarioCritico()) {
            // No mostrar nada fuera de horario
            return;
        }

        try {
            // Obtener alertas no resueltas
            $alertas = DB::table('alertas_sincronizacion')
                ->where('resuelta', 0)
                ->orderBy('severidad', 'desc')
                ->orderBy('generada_en', 'desc')
                ->get();

            if (count($alertas) > 0) {
                $this->mostrarAlertas($alertas);
            } else {
                $this->info("✅ Sin alertas - Sistema OK");
            }

            // Verificar fallos sin resolver
            $fallos = DB::table('sync_fallidas')
                ->where('resuelta', 0)
                ->where('intentos', '>', 3)
                ->get();

            if (count($fallos) > 0) {
                $this->mostrarFallos($fallos);
            }

        } catch (\Exception $e) {
            $this->error("Error checking alerts: {$e->getMessage()}");
        }
    }

    /**
     * ¿Es horario crítico ahora?
     */
    private function esHorarioCritico()
    {
        $ahora = Carbon::now();
        $dia_semana = strtolower($ahora->dayName);
        $hora_actual = $ahora->format('H:i');

        // Domingos: NO
        if ($dia_semana === 'sunday') {
            return false;
        }

        // Lunes a Sábado: verificar horarios
        $is_working = false;

        // 09:00 - 13:00
        if ($hora_actual >= '09:00' && $hora_actual < '13:00') {
            $is_working = true;
        }

        // 16:00 - 21:00
        if ($hora_actual >= '16:00' && $hora_actual < '21:00') {
            $is_working = true;
        }

        return $is_working;
    }

    /**
     * Mostrar alertas
     */
    private function mostrarAlertas($alertas)
    {
        $this->line("");
        $this->line("╔════════════════════════════════════════════╗");
        $this->line("║         🚨 ALERTAS DE SINCRONIZACIÓN       ║");
        $this->line("╚════════════════════════════════════════════╝");

        foreach ($alertas as $alerta) {
            $icono = $alerta->severidad === 'CRITICA' ? '🔴' : '🟠';
            $tiempo = Carbon::parse($alerta->generada_en)->diffForHumans();

            $this->line("");
            $this->line("$icono {$alerta->tipo} [{$alerta->severidad}]");
            $this->line("   Mensaje: {$alerta->mensaje}");
            $this->line("   Hace: $tiempo");
        }

        $this->line("");
    }

    /**
     * Mostrar fallos
     */
    private function mostrarFallos($fallos)
    {
        $this->line("");
        $this->line("╔════════════════════════════════════════════╗");
        $this->line("║       ⚠️  SKUs CON MÚLTIPLES FALLOS        ║");
        $this->line("╚════════════════════════════════════════════╝");

        foreach ($fallos as $fallo) {
            $this->line("");
            $this->line("⚠️  {$fallo->sku}");
            $this->line("   Intentos: {$fallo->intentos}");
            $this->line("   Motivo: {$fallo->motivo_fallo}");
        }

        $this->line("");
    }
}