<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\OdooClient;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReconcileStock extends Command
{
    protected $signature = 'stock:reconcile';
    protected $description = 'Reconcilia stock entre Local y Odoo cada 2 minutos';

    public function handle()
    {
        $this->info("🔄 [RECONCILE] Iniciando...");
        
        try {
            $reconciliaciones = 0;
            $inconsistencias = 0;
            $odoo = new OdooClient();

            // Obtener SKUs únicos
            $skus = DB::table('eventos_stock')
                ->select('sku')
                ->distinct()
                ->get();

            $this->info("📊 SKUs a reconciliar: " . count($skus));

            foreach ($skus as $sku_obj) {
                $sku = $sku_obj->sku;
                $this->info("🔍 Reconciliando: $sku");

                try {
                    // Stock local: sum de eventos SINCRONIZADOS
                    $stock_local = DB::table('eventos_stock')
                        ->where('sku', $sku)
                        ->where('estado', 'SINCRONIZADO')
                        ->sum('qty');

                    // Stock Odoo: vía XML-RPC
                    $products = $odoo->search_read(
                        'product.product',
                        [['default_code', '=', $sku]],
                        ['id', 'name']
                    );

                    if (empty($products)) {
                        $this->warn("⚠️  Producto no encontrado en Odoo: $sku");
                        continue;
                    }

                    $product_id = $products[0]['id'];
                    $locations = $odoo->search_read(
                        'stock.location',
                        [['name', '=', 'Stock']],
                        ['id', 'name']
                    );
                    $location_id = !empty($locations) ? $locations[0]['id'] : 8;

                    $quants = $odoo->search_read(
                        'stock.quant',
                        [
                            ['product_id', '=', $product_id],
                            ['location_id', '=', $location_id]
                        ],
                        ['id', 'quantity']
                    );

                    $stock_odoo = !empty($quants) ? $quants[0]['quantity'] : 0;

                    // Calcular diferencia
                    $diferencia = $stock_local - $stock_odoo;

                    // Registrar en historial
                    DB::table('reconciliaciones_historial')->insert([
                        'id' => \Illuminate\Support\Str::uuid(),
                        'sku' => $sku,
                        'producto_id' => $product_id,
                        'stock_local' => $stock_local,
                        'stock_odoo' => $stock_odoo,
                        'diferencia' => $diferencia,
                        'accion' => $diferencia == 0 ? 'SIN_DIFERENCIA' : 'DETECTADA',
                        'motivo' => "Reconciliación automática",
                        'usuario' => 'reconcile-auto',
                        'creado_en' => Carbon::now()
                    ]);

                    $reconciliaciones++;

                    if ($diferencia != 0) {
                $this->warn("⚠️  INCONSISTENCIA: $sku (Local: $stock_local, Odoo: $stock_odoo, Diferencia: $diferencia)");
                $inconsistencias++;
                
                // 🔧 CREAR EVENTO DE CORRECCIÓN AUTOMÁTICO
                $evento_id = \Illuminate\Support\Str::uuid();
                DB::table('eventos_stock')->insert([
                    'id' => $evento_id,
                    'tipo' => 'AJUSTE',
                    'sku' => $sku,
                    'qty' => $diferencia,
                    'origen' => 'RECONCILIACION',
                    'usuario' => 'reconcile-auto',
                    'sucursal' => 'SISTEMA',
                    'estado' => 'PENDIENTE',
                    'motivo' => "Corrección automática: Local $stock_local vs Odoo $stock_odoo",
                    'created_at' => Carbon::now(),
                    'timestamp' => Carbon::now()
                ]);
                
                $this->info("✅ Evento de corrección creado: $evento_id (qty: $diferencia)");

                                } else {
                                    $this->info("✅ OK: $sku");
                                }

                            } catch (\Exception $e) {
                                $this->error("❌ Error en $sku: {$e->getMessage()}");
                            }
                        }

                        $this->info("📊 COMPLETADO. Reconciliaciones: $reconciliaciones, Inconsistencias: $inconsistencias");

                    } catch (\Exception $e) {
                        $this->error("🔴 Error: {$e->getMessage()}");
                    }
                }
            }