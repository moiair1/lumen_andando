<?php

namespace App\Http\Controllers;

use App\Services\OdooClient;
use Illuminate\Support\Facades\Log;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class SalesController extends Controller
{
    /**
     * Recibir ventas desde Odoo (Webhook)
     * POST /api/sales/webhook
     */
    public function receive(Request $request)
    {
        try {
            $sku = $request->input('sku');
            $qty = $request->input('qty');
            $sucursal = $request->input('sucursal');
            $odoo_sale_id = $request->input('odoo_sale_id');
            $fecha_venta = $request->input('fecha_venta', Carbon::now());

            // Validar datos
            if (!$sku || !$qty || !$sucursal || !$odoo_sale_id) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Faltan campos requeridos: sku, qty, sucursal, odoo_sale_id'
                ], 400);
            }

            // Insertar en inbox_sales
            DB::table('inbox_sales')->insert([
                'sku' => $sku,
                'qty' => $qty,
                'sucursal' => $sucursal,
                'fecha_venta' => $fecha_venta,
                'odoo_sale_id' => $odoo_sale_id,
                'estado' => 'PENDIENTE',
                'fecha_recibida' => Carbon::now(),
            ]);

            // Registrar en log
            DB::table('inbox_sales_log')->insert([
                'accion' => 'WEBHOOK_RECIBIDO',
                'detalles' => "Venta recibida: {$qty} x {$sku} en {$sucursal}",
                'fecha' => Carbon::now(),
            ]);

            return response()->json([
                'ok' => true,
                'message' => 'Venta recibida correctamente',
                'sku' => $sku,
                'qty' => $qty
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Procesar ventas pendientes
     * POST /api/sales/process
     */
    public function process(Request $request)
    {
        try {
            $startTime = microtime(true);
            $procesadas = 0;
            $errores = 0;

            // Leer ventas PENDIENTES
            $ventas = DB::table('inbox_sales')
                ->where('estado', 'PENDIENTE')
                ->get();

            foreach ($ventas as $venta) {
                try {
                    // Validar que sucursal existe en sucursal_map
                    $sucursal_map = DB::table('sucursal_map')
                        ->where('sucursal', $venta->sucursal)
                        ->first();

                    if (!$sucursal_map) {
                        DB::table('inbox_sales')
                            ->where('id', $venta->id)
                            ->update([
                                'estado' => 'ERROR',
                                'error_msg' => 'Sucursal no mapeada: ' . $venta->sucursal
                            ]);
                        $errores++;
                        continue;
                    }

                    // Validar que SKU existe en Odoo (consultar product.product)
                    // Por ahora solo lo registramos

                    // INVERTIR la cantidad (venta = resta)
                    $qty_delta = $venta->qty * -1;

                    // Insertar en outbox_stock_delta
                    DB::table('outbox_stock_delta')->insert([
                        'sku_base' => $venta->sku,
                        'sucursal' => $venta->sucursal,
                        'qty' => $qty_delta,
                        'is_delta' => 1,
                        'ts_event' => $venta->fecha_venta,
                        'processed_at' => null, // Pendiente de sincronizar
                    ]);

                    // Marcar como PROCESADO
                    DB::table('inbox_sales')
                        ->where('id', $venta->id)
                        ->update([
                            'estado' => 'PROCESADO'
                        ]);

                    // Registrar en log
                    DB::table('inbox_sales_log')->insert([
                        'sales_id' => $venta->id,
                        'accion' => 'PROCESADA',
                        'detalles' => "Venta procesada: {$qty_delta} x {$venta->sku}",
                        'fecha' => Carbon::now(),
                    ]);

                    $procesadas++;

                } catch (\Exception $e) {
                    DB::table('inbox_sales')
                        ->where('id', $venta->id)
                        ->update([
                            'estado' => 'ERROR',
                            'error_msg' => $e->getMessage()
                        ]);
                    $errores++;
                }
            }

            $duration = (microtime(true) - $startTime) * 1000; // ms

            return response()->json([
                'ok' => true,
                'procesadas' => $procesadas,
                'errores' => $errores,
                'total' => $procesadas + $errores,
                'duration_ms' => round($duration, 2)
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Consultar ventas pendientes en Odoo
     * GET /api/odoo/sales/pending
     */
    public function getPending(Request $request)
    {
        try {
            $sync_control = DB::table('sync_control')->find(1);

            return response()->json([
                'ok' => true,
                'message' => 'Endpoint preparado para consultar Odoo',
                'ultima_consulta' => $sync_control->ultima_consulta,
                'nota' => 'Próximo paso: implementar XML-RPC a Odoo 19'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
 * Detectar conflictos entre BD local y Odoo
 * POST /api/stock/detect-conflicts
 */
public function detectConflicts(Request $request)
{
    try {
        $conflictos = [];
        
        // Leer todos los cambios pendientes en outbox_stock_delta
        $deltas = DB::table('outbox_stock_delta')
            ->where('processed_at', null)
            ->get();
        
        foreach ($deltas as $delta) {
            // Para cada cambio, comparar con Odoo
            // (Aquí simplemente registramos que hay datos)
            $conflictos[] = [
                'sku_base' => $delta->sku_base,
                'sucursal' => $delta->sucursal,
                'qty_delta' => $delta->qty,
                'estado' => 'PENDIENTE_DE_VERIFICAR',
                'ts_event' => $delta->ts_event,
                'mensaje' => "Cambio pendiente: {$delta->qty} x {$delta->sku_base}"
            ];
        }
        
        return response()->json([
            'ok' => true,
            'conflictos_detectados' => count($conflictos),
            'detalles' => $conflictos,
            'mensaje' => count($conflictos) > 0 
                ? 'Hay cambios pendientes de sincronizar'
                : 'Sin conflictos, listo para push-batch'
        ], 200);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}




/**
 * Crear evento de stock
 * POST /api/events/create
 */
public function createEvent(Request $request)
{
    try {
        $tipo = $request->input('tipo');              // VENTA, AJUSTE, DEVOLUCION, INGRESO
        $sku = $request->input('sku');
        $qty = $request->input('qty');                // Puede ser negativo
        $origen = $request->input('origen');          // LOCAL o ODOO
        $usuario = $request->input('usuario', 'system');
        $sucursal = $request->input('sucursal');
        $motivo = $request->input('motivo', '');
        $metadata = $request->input('metadata', null); // JSON adicional
        
        // Generar UUID
        $evento_id = (string) \Illuminate\Support\Str::uuid();
        
        // Validar datos
        if (!$tipo || !$sku || $qty === null || !$origen || !$sucursal) {
            return response()->json([
                'ok' => false,
                'error' => 'Faltan campos requeridos'
            ], 400);
        }
        
        // Validar tipos válidos
        $tipos_validos = ['VENTA', 'AJUSTE', 'DEVOLUCION', 'INGRESO', 'CORRECCION'];
        if (!in_array($tipo, $tipos_validos)) {
            return response()->json([
                'ok' => false,
                'error' => 'Tipo de evento inválido'
            ], 400);
        }
        
        // Crear evento
        DB::table('eventos_stock')->insert([
            'id' => $evento_id,
            'tipo' => $tipo,
            'sku' => $sku,
            'qty' => $qty,
            'origen' => $origen,
            'usuario' => $usuario,
            'sucursal' => $sucursal,
            'motivo' => $motivo,
            'estado' => 'PENDIENTE',
            'metadata' => is_array($metadata) ? json_encode($metadata) : $metadata,
        ]);
        
        return response()->json([
            'ok' => true,
            'evento_id' => $evento_id,
            'message' => 'Evento creado correctamente',
            'tipo' => $tipo,
            'sku' => $sku,
            'qty' => $qty
        ], 201);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}




/**
 * Aplicar eventos pendientes
 * POST /api/events/apply
 */
public function aplicarEventos(Request $request)
{
    try {
        $aplicados = 0;
        $errores = 0;
        
        // Leer eventos PENDIENTES (de cualquier origen)
        $eventos = DB::table('eventos_stock')
            ->where('estado', 'PENDIENTE')
            ->get();
        
        foreach ($eventos as $evento) {
            try {
                // Marcar como APLICADO
                DB::table('eventos_stock')
                    ->where('id', $evento->id)
                    ->update([
                        'estado' => 'APLICADO',
                        'aplicado_en_destino_at' => Carbon::now()
                    ]);
                
                // Registrar en historial
                DB::table('eventos_historial')->insert([
                    'evento_id' => $evento->id,
                    'estado_anterior' => 'PENDIENTE',
                    'estado_nuevo' => 'APLICADO',
                    'razon' => 'Evento aplicado',
                    'usuario' => 'system'
                ]);
                
                $aplicados++;
                
            } catch (\Exception $e) {
                $errores++;
            }
        }
        
        return response()->json([
            'ok' => true,
            'aplicados' => $aplicados,
            'errores' => $errores,
            'total' => $aplicados + $errores
        ], 200);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}


/**
 * Sincronizar eventos a Odoo via XML-RPC
 * POST /api/events/sync-to-odoo
 */
public function sincronizarEventos(Request $request)
{
    try {
        $sincronizados = 0;
        $errores = 0;
        $detalles = [];
        
        // Leer eventos APLICADOS
        $eventos = DB::table('eventos_stock')
            ->where('estado', 'APLICADO')
            ->get();
        
        if (empty($eventos)) {
            return response()->json([
                'ok' => true,
                'message' => 'No hay eventos para sincronizar',
                'sincronizados' => 0,
                'errores' => 0,
                'total' => 0
            ], 200);
        }
        
        // Conectar a Odoo
        try {
            $odoo = new OdooClient();
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => 'No se pudo conectar a Odoo: ' . $e->getMessage()
            ], 500);
        }
        
        foreach ($eventos as $evento) {
            try {
                Log::info("Sincronizando evento a Odoo", [
                    'evento_id' => $evento->id,
                    'sku' => $evento->sku,
                    'qty' => $evento->qty,
                    'origen' => $evento->origen
                ]);
                
                // 1. Buscar producto en Odoo por SKU
                $products = $odoo->search_read(
                    'product.product',
                    [['default_code', '=', $evento->sku]],
                    ['id', 'name', 'default_code']
                );
                
                if (empty($products)) {
                    throw new \Exception("Producto no encontrado en Odoo: " . $evento->sku);
                }
                
                $product_id = $products[0]['id'];
                $product_name = $products[0]['name'];
                
                Log::info("Producto encontrado en Odoo", [
                    'product_id' => $product_id,
                    'product_name' => $product_name
                ]);
                
                // 2. Obtener ubicación por defecto (Stock)
                $locations = $odoo->search_read(
                    'stock.location',
                    [['name', '=', 'Stock']],
                    ['id', 'name']
                );
                
                $location_id = !empty($locations) ? $locations[0]['id'] : 8; // 8 es Stock por defecto
                
                // 3. Obtener stock actual
                $quants = $odoo->search_read(
                    'stock.quant',
                    [
                        ['product_id', '=', $product_id],
                        ['location_id', '=', $location_id]
                    ],
                    ['id', 'quantity']
                );
                
                $old_qty = !empty($quants) ? $quants[0]['quantity'] : 0;
                $new_qty = $old_qty + $evento->qty;
                
                // 4. Actualizar stock en Odoo
                $result = $odoo->updateStock($product_id, $location_id, $new_qty);
                
                Log::info("Stock actualizado en Odoo", [
                    'product_id' => $product_id,
                    'old_qty' => $old_qty,
                    'change' => $evento->qty,
                    'new_qty' => $new_qty
                ]);
                
                // 5. Marcar como SINCRONIZADO en nuestra BD
                DB::table('eventos_stock')
                    ->where('id', $evento->id)
                    ->update([
                        'estado' => 'SINCRONIZADO',
                        'aplicado_en_destino_at' => Carbon::now(),
                        'odoo_event_id' => $product_id
                    ]);
                
                // 6. Registrar en historial
                DB::table('eventos_historial')->insert([
                    'evento_id' => $evento->id,
                    'estado_anterior' => 'APLICADO',
                    'estado_nuevo' => 'SINCRONIZADO',
                    'razon' => 'Evento sincronizado a Odoo via XML-RPC',
                    'usuario' => 'system'
                ]);
                
                $sincronizados++;
                $detalles[] = [
                    'evento_id' => $evento->id,
                    'sku' => $evento->sku,
                    'product_id' => $product_id,
                    'product_name' => $product_name,
                    'qty_change' => $evento->qty,
                    'old_qty' => $old_qty,
                    'new_qty' => $new_qty,
                    'status' => 'OK'
                ];
                
            } catch (\Exception $e) {
                $errores++;
                
                Log::error("Error sincronizando evento a Odoo", [
                    'evento_id' => $evento->id,
                    'sku' => $evento->sku,
                    'error' => $e->getMessage()
                ]);
                
                $detalles[] = [
                    'evento_id' => $evento->id,
                    'sku' => $evento->sku,
                    'status' => 'ERROR',
                    'error' => $e->getMessage()
                ];
            }
        }
        
        return response()->json([
            'ok' => true,
            'sincronizados' => $sincronizados,
            'errores' => $errores,
            'total' => $sincronizados + $errores,
            'detalles' => $detalles
        ], 200);
        
    } catch (\Exception $e) {
        Log::error("Error general en sincronizarEventos", ['error' => $e->getMessage()]);
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}




/**
 * Probar conexión a Odoo
 * GET /api/odoo/test-connection
 */
public function testOdooConnection(Request $request)
{
    try {
        $odoo = new OdooClient();
        $connection = $odoo->testConnection();
        
        return response()->json([
            'ok' => true,
            'message' => 'Conexión a Odoo exitosa',
            'connection' => $connection
        ], 200);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}




/**
 * Obtener stock actual de Odoo
 * GET /api/odoo/stock/:sku
 */
public function getOdooStock($sku)
{
    try {
        $odoo = new OdooClient();
        
        // Buscar producto por SKU
        $products = $odoo->search_read(
            'product.product',
            [['default_code', '=', $sku]],
            ['id', 'name', 'default_code']
        );
        
        if (empty($products)) {
            return response()->json([
                'ok' => false,
                'error' => 'Producto no encontrado en Odoo: ' . $sku
            ], 404);
        }
        
        $product_id = $products[0]['id'];
        
        // Obtener ubicación por defecto
        $locations = $odoo->search_read(
            'stock.location',
            [['name', '=', 'Stock']],
            ['id', 'name']
        );
        
        $location_id = !empty($locations) ? $locations[0]['id'] : 8;
        
        // Obtener stock (quant)
        $quants = $odoo->search_read(
            'stock.quant',
            [
                ['product_id', '=', $product_id],
                ['location_id', '=', $location_id]
            ],
            ['id', 'quantity']
        );
        
        $quantity = !empty($quants) ? $quants[0]['quantity'] : 0;
        
        return response()->json([
            'ok' => true,
            'sku' => $sku,
            'product_id' => $product_id,
            'product_name' => $products[0]['name'],
            'location_id' => $location_id,
            'quantity' => $quantity
        ], 200);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}




}
