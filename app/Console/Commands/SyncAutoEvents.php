<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\OdooClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class SyncAutoEvents extends Command
{
    protected $signature = 'sync:auto-events';
    protected $description = 'Sincroniza eventos automáticamente a Odoo cada minuto (Multi-sucursal con auto-creación)';

    // Mapeo de sucursales a ubicaciones en Odoo
    // ESCALABLE: Solo agregar nuevas sucursales aquí
    protected $sucursalMap = [
        'LUA'   => 'WH/Existencias',       // ← WH es LUA principal
        'SOCHI' => 'SOCHI/Existencias',
        'M6'    => 'M6/Existencias',
        // Agrega más sucursales aquí sin modificar el resto del código
        // 'NUEVASUCURSAL' => 'NUEVASUCURSAL/Existencias',
    ];

    public function handle()
    {
        $this->info("🔄 [SYNC MULTI-SUCURSAL AUTOMÁTICO] Iniciando...");
        
        try {
            $eventos = DB::table('eventos_stock')
                ->where('estado', 'APLICADO')
                ->get();

            $this->info("📊 Eventos encontrados: " . count($eventos));

            if (count($eventos) == 0) {
                $this->info("⚠️  No hay eventos APLICADOS");
                return;
            }

            $sincronizados = 0;
            $fallos = 0;
            $creados = 0;
            $odoo = new OdooClient();

            foreach ($eventos as $evento) {
                $this->info("\n⏳ Procesando: {$evento->sku} (qty: {$evento->qty}) - Sucursal: {$evento->sucursal}");

                try {
                    // Validar que la sucursal existe en el mapeo
                    if (!isset($this->sucursalMap[$evento->sucursal])) {
                        $this->warn("❌ Sucursal NO configurada: {$evento->sucursal}");
                        $this->warn("   Sucursales disponibles: " . implode(', ', array_keys($this->sucursalMap)));
                        $fallos++;
                        continue;
                    }

                    $ubicacion_odoo = $this->sucursalMap[$evento->sucursal];

                    // Buscar producto en Odoo
                    $products = $odoo->search_read(
                        'product.product',
                        [['default_code', '=', $evento->sku]],
                        ['id', 'name']
                    );

                    if (empty($products)) {
                        $this->warn("❌ Producto no encontrado: {$evento->sku}");
                        $fallos++;
                        continue;
                    }

                    $product_id = $products[0]['id'];

                    // Buscar TODOS los quants del producto (todas las ubicaciones)
                    $all_quants = $odoo->search_read(
                        'stock.quant',
                        [['product_id', '=', $product_id]],
                        ['id', 'quantity', 'location_id']
                    );

                    // Filtrar: excluir Inventory adjustment
                    $quants_validos = array_filter($all_quants ?? [], function($q) {
                        $location_name = $q['location_id'][1] ?? '';
                        return strpos($location_name, 'Inventory adjustment') === false;
                    });

                    // Calcular stock total actual
                    $total_stock = 0;
                    foreach ($quants_validos as $quant) {
                        $total_stock += $quant['quantity'];
                    }

                    // Nuevo stock total
                    $new_total = $total_stock + $evento->qty;

                    $this->info("✅ Stock total actual: $total_stock, Cambio: {$evento->qty}, Nuevo total: $new_total");

                    // Buscar quant EXACTO en la ubicación de la sucursal
                    $sucursal_quant = null;
                    foreach ($all_quants ?? [] as $q) {
                        $location_name = $q['location_id'][1] ?? '';
                        
                        // Búsqueda EXACTA: ubicación de la sucursal
                        if (trim($location_name) === $ubicacion_odoo) {
                            $sucursal_quant = $q;
                            $this->info("🎯 Ubicación correcta encontrada: $location_name");
                            break;
                        }
                    }

                    if ($sucursal_quant) {
                        // CASO 1: Quant EXISTE → Actualizar
                        $old_qty = $sucursal_quant['quantity'];
                        $new_qty = $old_qty + $evento->qty;
                        
                        $this->info("📝 Actualizando quant existente ID: {$sucursal_quant['id']}");
                        $this->info("📊 Cambio en {$ubicacion_odoo}: $old_qty → $new_qty");
                        
                        $odoo->execute_kw('stock.quant', 'write', [
                            [$sucursal_quant['id']], 
                            ['quantity' => $new_qty]
                        ]);
                        
                        $this->info("✅ ACTUALIZADO {$ubicacion_odoo}: $old_qty → $new_qty");

                    } else {
                        // CASO 2: Quant NO EXISTE → Crear automáticamente
                        $this->warn("⚠️  No se encontró $ubicacion_odoo para {$evento->sku}");
                        $this->info("🔨 CREANDO quant automáticamente...");
                        
                        // Buscar location_id de la sucursal
                        $locations = $odoo->search_read(
                            'stock.location',
                            [['name', '=', $ubicacion_odoo]],
                            ['id', 'name']
                        );

                        if (empty($locations)) {
                            $this->error("❌ Ubicación NO EXISTE en Odoo: $ubicacion_odoo");
                            $this->warn("   Debe crear primero la ubicación en Odoo");
                            $fallos++;
                            continue;
                        }

                        $location_id = $locations[0]['id'];
                        $new_qty = $evento->qty;

                        $this->info("📝 Creando nuevo quant:");
                        $this->info("   Producto: {$evento->sku} (ID: $product_id)");
                        $this->info("   Ubicación: $ubicacion_odoo (ID: $location_id)");
                        $this->info("   Cantidad inicial: $new_qty");

                        // Crear nuevo quant
                        $quant_id = $odoo->execute_kw('stock.quant', 'create', [[
                            'product_id' => $product_id,
                            'location_id' => $location_id,
                            'quantity' => $new_qty
                        ]]);

                        $this->info("✅ QUANT CREADO exitosamente (ID: $quant_id)");
                        $this->info("✅ {$ubicacion_odoo}: 0 → $new_qty");
                        $creados++;
                    }

                    // Marcar como SINCRONIZADO
                    DB::table('eventos_stock')
                        ->where('id', $evento->id)
                        ->update(['estado' => 'SINCRONIZADO']);

                    $sincronizados++;
                    $this->info("✅ SINCRONIZADO: {$evento->sku} ({$evento->sucursal})\n");

                } catch (\Exception $e) {
                    $this->error("❌ Error en {$evento->sku}: {$e->getMessage()}");
                    Log::error("SyncAutoEvents Error: {$e->getMessage()}", [
                        'evento' => $evento,
                        'ubicacion' => $this->sucursalMap[$evento->sucursal] ?? 'desconocida'
                    ]);
                    $fallos++;
                }
            }

            $this->info("\n" . str_repeat("═", 60));
            $this->info("📊 COMPLETADO");
            $this->info("✅ Sincronizados: $sincronizados");
            $this->info("🔨 Quants creados: $creados");
            $this->info("❌ Fallos: $fallos");
            $this->info(str_repeat("═", 60));

        } catch (\Exception $e) {
            $this->error("🔴 Error general: {$e->getMessage()}");
            Log::error("SyncAutoEvents Error general: {$e->getMessage()}");
        }
    }
}