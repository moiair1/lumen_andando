<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\OdooClient;

/**
 * Controlador para sincronización de STOCK - LUMEN v3
 * Versión FINAL - Simplificada, sin action_apply_inventory
 * 
 * @version 3.0.0 - LUMEN ONLY
 * @date 2025-11-03
 */
class OdooStockController extends Controller
{
    protected $odoo;
    protected $batchLimit;
    protected $dryRun;

    public function __construct(OdooClient $odoo)
    {
        $this->odoo = $odoo;
        $this->batchLimit = (int) env('BATCH_LIMIT', 100);
        $this->dryRun = (bool) env('SYNC_DRY_RUN', 0);
    }

    /**
     * POST /api/stock/push-batch
     * Sincroniza stock desde outbox_stock_delta a Odoo 19
     */
    public function pushBatch(Request $request)
    {
        $startTime = microtime(true);
        $dryRun = (bool) $request->input('dry_run', $this->dryRun);
        $limit = (int) $request->input('limit', $this->batchLimit);
        
        Log::info('=== INICIO push-batch stock ===', [
            'dry_run' => $dryRun,
            'limit' => $limit,
            'timestamp' => date('Y-m-d H:i:s')
        ]);
        
        // Leer items pendientes
        try {
            $items = DB::table('outbox_stock_delta')
                ->whereNull('processed_at')
                ->orderBy('ts_event', 'asc')
                ->limit($limit)
                ->get();
        } catch (\Exception $e) {
            Log::error('Error leyendo outbox_stock_delta', [
                'error' => $e->getMessage()
            ]);
            return response()->json([
                'ok' => false,
                'error' => 'Error leyendo base de datos',
                'message' => $e->getMessage()
            ], 500);
        }
        
        if ($items->isEmpty()) {
            Log::info('No hay items pendientes');
            return response()->json([
                'ok' => true,
                'message' => 'No hay items pendientes',
                'taken' => 0,
                'processed' => 0,
                'errors' => 0
            ]);
        }
        
        Log::info('Items pendientes encontrados', ['count' => $items->count()]);
        
        // Modo dry_run (preview)
        if ($dryRun) {
            return response()->json([
                'ok' => true,
                'dry_run' => true,
                'taken' => $items->count(),
                'preview' => $items->take(5)->map(function($i) {
                    return [
                        'id' => $i->id,
                        'sku' => $i->sku_base,
                        'sucursal' => $i->sucursal,
                        'qty' => $i->qty,
                        'is_delta' => (bool) $i->is_delta,
                        'tipo' => $i->is_delta ? 'DELTA' : 'SET ABSOLUTO'
                    ];
                })->toArray()
            ]);
        }
        
        // Procesar items
        $processed = 0;
        $errors = 0;
        $errorDetails = [];
        
        foreach ($items as $item) {
            try {
                Log::info('Procesando item', [
                    'id' => $item->id,
                    'sku' => $item->sku_base,
                    'sucursal' => $item->sucursal,
                    'qty' => $item->qty,
                    'is_delta' => (bool) $item->is_delta
                ]);
                
                // Validar datos
                if (empty($item->sku_base) || empty($item->sucursal)) {
                    throw new \Exception("SKU o sucursal vacío");
                }
                
                // Obtener mapeo de sucursal
                $mapping = DB::table('sucursal_map')
                    ->where('sucursal', $item->sucursal)
                    ->first();
                
                if (!$mapping) {
                    throw new \Exception("Sucursal no mapeada: {$item->sucursal}");
                }
                
                $locationId = $mapping->location_id;
                
                // Buscar producto en Odoo por default_code (SKU)
                $products = $this->odoo->search_read(
                    'product.product',
                    [['default_code', '=', $item->sku_base]],
                    ['id']
                );
                
                if (empty($products)) {
                    throw new \Exception("Producto no existe en Odoo: {$item->sku_base}");
                }
                
                $productId = $products[0]['id'];
                
                // Interpretar is_delta
                $isDelta = (bool) $item->is_delta;
                
                // LLAMAR A updateStock CON is_delta
                $result = $this->odoo->updateStock(
                    $productId,
                    $locationId,
                    (float) $item->qty,
                    $isDelta
                );
                
                // Marcar como procesado
                DB::table('outbox_stock_delta')
                    ->where('id', $item->id)
                    ->update([
                        'processed_at' => DB::raw('SYSUTCDATETIME()'),
                        'product_id' => $productId,
                        'location_id' => $locationId,
                        'error_msg' => null
                    ]);
                
                $processed++;
                
                Log::info('Item procesado correctamente', [
                    'sku' => $item->sku_base,
                    'product_id' => $productId,
                    'location_id' => $locationId,
                    'qty' => $item->qty,
                    'is_delta' => $isDelta,
                    'result' => $result
                ]);
                
            } catch (\Exception $e) {
                $errors++;
                $errorMsg = substr($e->getMessage(), 0, 1000);
                
                DB::table('outbox_stock_delta')
                    ->where('id', $item->id)
                    ->update(['error_msg' => $errorMsg]);
                
                $errorDetails[] = [
                    'id' => $item->id,
                    'sku' => $item->sku_base,
                    'sucursal' => $item->sucursal,
                    'error' => $errorMsg
                ];
                
                Log::error('Error procesando item', [
                    'id' => $item->id,
                    'sku' => $item->sku_base,
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        // Calcular duración
        $duration = round((microtime(true) - $startTime) * 1000);
        
        Log::info('=== FIN push-batch stock ===', [
            'taken' => $items->count(),
            'processed' => $processed,
            'errors' => $errors,
            'duration_ms' => $duration
        ]);
        
        // Registrar en webhook_logs
        try {
            DB::table('webhook_logs')->insert([
                'fechaUtc' => DB::raw('SYSUTCDATETIME()'),
                'endpoint' => 'api/stock/push-batch',
                'method' => 'POST',
                'httpStatus' => 200,
                'taken' => $items->count(),
                'processed' => $processed,
                'errors' => $errors,
                'duration_ms' => $duration
            ]);
        } catch (\Exception $e) {
            Log::warning('Error registrando log', ['error' => $e->getMessage()]);
        }
        
        // Respuesta
        $response = [
            'ok' => true,
            'taken' => $items->count(),
            'processed' => $processed,
            'errors' => $errors,
            'duration_ms' => $duration,
            'success_rate' => $items->count() > 0 
                ? round(($processed / $items->count()) * 100, 2) . '%' 
                : '0%'
        ];
        
        if (!empty($errorDetails)) {
            $response['error_details'] = $errorDetails;
        }
        
        return response()->json($response);
    }
}