<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\OdooClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

class SyncFromOdoo extends Command
{
    protected $signature = 'sync:from-odoo';
    protected $description = 'Sincroniza cambios de Odoo a Local cada minuto (Bidireccional)';

    private $odoo;
    private $ciclo_id;

    public function handle()
    {
        $this->ciclo_id = Str::uuid();
        $this->odoo = new OdooClient();

        $this->info("🔄 [SYNC FROM ODOO] Iniciando ciclo: {$this->ciclo_id}");

        try {
            // PASO 1: Obtener todos los SKUs en BD
            $skus = DB::table('last_stock_sync')
                ->select('sku', 'product_id', 'stock_actual')
                ->get();

            if (count($skus) == 0) {
                $this->warn("⚠️  No hay SKUs registrados. Inicializando...");
                $this->inicializarSkus();
                return;
            }

            $this->info("📊 SKUs a verificar: " . count($skus));

            $sincronizados = 0;
            $cambios_detectados = 0;
            $fallos = 0;

            // PASO 2: Para cada SKU, comparar stock
            foreach ($skus as $sku_obj) {
                try {
                    $sku = $sku_obj->sku;
                    $product_id = $sku_obj->product_id;
                    $stock_anterior = $sku_obj->stock_actual;

                    // PASO 3: Obtener stock actual de Odoo
                    $stock_actual = $this->obtenerStockOdoo($sku, $product_id);

                    if ($stock_actual === null) {
                        $this->error("❌ No se pudo obtener stock de $sku");
                        $fallos++;
                        $this->registrarFallo($sku, $product_id, "No se obtuvo stock de Odoo");
                        continue;
                    }

                    // PASO 4: Comparar stocks
                    if ($stock_anterior != $stock_actual) {
                        $this->info("🔍 CAMBIO DETECTADO: $sku (ODOO: $stock_anterior → $stock_actual)");
                        
                        $cambios_detectados++;
                        $evento_creado = $this->crearEventoAutomatico(
                            $sku,
                            $stock_anterior,
                            $stock_actual,
                            $product_id
                        );

                        if ($evento_creado) {
                            $sincronizados++;
                            $this->registrarLog(
                                $sku,
                                $stock_anterior,
                                $stock_actual,
                                'EXITOSO',
                                $evento_creado
                            );
                            $this->info("✅ Evento creado: {$evento_creado}");
                        } else {
                            $fallos++;
                            $this->error("❌ Error al crear evento para $sku");
                        }
                    } else {
                        $this->info("✅ OK: $sku (sin cambios)");
                        $this->registrarLog(
                            $sku,
                            $stock_anterior,
                            $stock_actual,
                            'EXITOSO',
                            null
                        );
                    }

                    // PASO 5: Actualizar last_stock_sync
                    DB::table('last_stock_sync')
                        ->where('sku', $sku)
                        ->update([
                            'stock_anterior' => $stock_anterior,
                            'stock_actual' => $stock_actual,
                            'leido_en' => Carbon::now(),
                            'sincronizado' => 1
                        ]);

                    // PASO 6: Limpiar sync_fallidas si existía
                    DB::table('sync_fallidas')
                        ->where('sku', $sku)
                        ->update([
                            'resuelta' => 1,
                            'resuelto_en' => Carbon::now()
                        ]);

                } catch (\Exception $e) {
                    $this->error("❌ Error en $sku: {$e->getMessage()}");
                    $fallos++;
                    $this->registrarFallo($sku ?? 'UNKNOWN', $product_id ?? 0, $e->getMessage());
                }
            }

            // RESULTADO FINAL
            $this->info("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
            $this->info("📊 CICLO COMPLETADO: {$this->ciclo_id}");
            $this->info("✅ Sincronizados: $sincronizados");
            $this->info("🔍 Cambios detectados: $cambios_detectados");
            $this->info("❌ Fallos: $fallos");
            $this->info("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");

            // Si hay fallos, generar alerta
            if ($fallos > 0) {
                $this->generarAlerta(
                    'FALLO_SINCRONIZACION',
                    "$fallos SKUs con fallo al sincronizar de Odoo",
                    'ALTA'
                );
            }

        } catch (\Exception $e) {
            $this->error("🔴 Error crítico: {$e->getMessage()}");
            $this->generarAlerta(
                'ERROR_CRITICO',
                "Error crítico en sincronización: {$e->getMessage()}",
                'CRITICA'
            );
        }
    }

        /**
 * Obtener stock actual de Odoo
 */
private function obtenerStockOdoo($sku, $product_id)
{
    try {
        // Buscar TODOS los quants para este producto
        $all_quants = $this->odoo->search_read(
            'stock.quant',
            [],
            ['id', 'product_id', 'quantity', 'location_id']
        );

        if (empty($all_quants)) {
            return 0;
        }

        // Filtrar: solo este producto y excluir Inventory adjustment
        $product_quants = array_filter($all_quants, function($q) use ($product_id) {
            $is_same_product = $q['product_id'][0] == $product_id;
            $location_name = $q['location_id'][1] ?? '';
            $is_not_inventory_adj = strpos($location_name, 'Inventory adjustment') === false;
            
            return $is_same_product && $is_not_inventory_adj;
        });

        if (empty($product_quants)) {
            return 0;
        }

        $total = 0;
        foreach ($product_quants as $quant) {
            $total += $quant['quantity'];
        }

        return $total;

    } catch (\Exception $e) {
        $this->error("Error obtener stock: {$e->getMessage()}");
        return null;
    }
}

/**
 * Crear evento automático en BD Local
 */
private function crearEventoAutomatico($sku, $stock_anterior, $stock_actual, $product_id)
{
    try {
        $qty_cambio = $stock_actual - $stock_anterior;

        $evento_id = Str::uuid();

        DB::table('eventos_stock')->insert([
            'id' => $evento_id,
            'tipo' => 'AJUSTE',
            'sku' => $sku,
            'qty' => abs($qty_cambio),
            'origen' => 'ODOO',
            'usuario' => 'sync-from-odoo',
            'sucursal' => 'SISTEMA',
            'estado' => 'APLICADO',
            'motivo' => "Sincronización bidireccional desde Odoo: $stock_anterior → $stock_actual",
            'created_at' => Carbon::now(),
            'timestamp' => Carbon::now()
        ]);

        // Marcar automáticamente como SINCRONIZADO
        DB::table('eventos_stock')
            ->where('id', $evento_id)
            ->update(['estado' => 'SINCRONIZADO']);

        return $evento_id;

    } catch (\Exception $e) {
        $this->error("Error crear evento: {$e->getMessage()}");
        return false;
    }
}






    private function inicializarSkus()
{
    try {
        $this->info("📦 Obteniendo productos de Odoo...");

        $products = $this->odoo->search_read(
            'product.product',
            [['default_code', '!=', false]],
            ['id', 'default_code', 'name']
        );

        $locations = $this->odoo->search_read(
            'stock.location',
            [['name', '=', 'Existencias']],
            ['id', 'name']
        );

        $location_id = !empty($locations) ? $locations[0]['id'] : 5;

        foreach ($products as $product) {
            $sku = $product['default_code'];

            $quants = $this->odoo->search_read(
                'stock.quant',
                [
                    ['product_id', '=', $product['id']],
                    ['location_id', '=', $location_id]
                ],
                ['id', 'quantity']
            );

            $stock = !empty($quants) ? $quants[0]['quantity'] : 0;

            DB::table('last_stock_sync')->updateOrInsert(
                ['sku' => $sku],
                [
                    'product_id' => $product['id'],
                    'stock_anterior' => $stock,
                    'stock_actual' => $stock,
                    'leido_en' => Carbon::now(),
                    'sincronizado' => 1
                ]
            );

            $this->info("✅ Inicializado: $sku ($stock)");
        }

        $this->info("✅ Inicialización completada");

    } catch (\Exception $e) {
        $this->error("Error inicializando SKUs: {$e->getMessage()}");
    }
}

    /**
     * Registrar fallo de sincronización
     */
    private function registrarFallo($sku, $product_id, $motivo)
    {
        try {
            $fallo_existente = DB::table('sync_fallidas')
                ->where('sku', $sku)
                ->where('resuelta', 0)
                ->first();

            if ($fallo_existente) {
                DB::table('sync_fallidas')
                    ->where('sku', $sku)
                    ->where('resuelta', 0)
                    ->increment('intentos');
            } else {
                DB::table('sync_fallidas')->insert([
                    'id' => Str::uuid(),
                    'sku' => $sku,
                    'product_id' => $product_id,
                    'tipo_intento' => 'LECTURA',
                    'motivo_fallo' => $motivo,
                    'intentos' => 1,
                    'ultimo_intento' => Carbon::now(),
                    'resuelta' => 0
                ]);
            }
        } catch (\Exception $e) {
            $this->error("Error registrar fallo: {$e->getMessage()}");
        }
    }

    /**
     * Registrar log de sincronización
     */
    private function registrarLog($sku, $stock_anterior, $stock_nuevo, $estado, $evento_id = null)
    {
        try {
            $tipo = $stock_nuevo > $stock_anterior ? 'AUMENTO' : ($stock_nuevo < $stock_anterior ? 'DISMINUCION' : 'SIN_CAMBIO');

            DB::table('sync_log')->insert([
                'id' => Str::uuid(),
                'ciclo_id' => $this->ciclo_id,
                'sku' => $sku,
                'stock_anterior' => $stock_anterior,
                'stock_nuevo' => $stock_nuevo,
                'tipo_cambio' => $tipo,
                'evento_creado_id' => $evento_id,
                'estado' => $estado,
                'ejecutado_en' => Carbon::now()
            ]);
        } catch (\Exception $e) {
            $this->error("Error registrar log: {$e->getMessage()}");
        }
    }

    /**
     * Generar alerta
     */
    private function generarAlerta($tipo, $mensaje, $severidad)
    {
        try {
            // Evitar alertas duplicadas en el mismo minuto
            $alerta_reciente = DB::table('alertas_sincronizacion')
                ->where('tipo', $tipo)
                ->where('resuelta', 0)
                ->where('generada_en', '>', Carbon::now()->subMinute())
                ->first();

            if (!$alerta_reciente) {
                DB::table('alertas_sincronizacion')->insert([
                    'id' => Str::uuid(),
                    'tipo' => $tipo,
                    'mensaje' => $mensaje,
                    'severidad' => $severidad,
                    'generada_en' => Carbon::now(),
                    'resuelta' => 0
                ]);

                $this->warn("🚨 ALERTA: $mensaje");
            }
        } catch (\Exception $e) {
            $this->error("Error generar alerta: {$e->getMessage()}");
        }
    }
}