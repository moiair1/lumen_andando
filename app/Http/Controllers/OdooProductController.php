<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\OdooClient;

/**
 * Controlador para sincronización de PRODUCTOS a Odoo 19
 * CON activación automática de rastreo de inventario
 */
class OdooProductController extends Controller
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

    public function pushBatch(Request $request)
    {
        $startTime = microtime(true);
        $dryRun = (bool) $request->input('dry_run', $this->dryRun);
        $limit = (int) $request->input('limit', $this->batchLimit);
        
        Log::info('=== INICIO push-batch productos ===', [
            'dry_run' => $dryRun,
            'limit' => $limit
        ]);
        
        try {
            $productos = DB::table('outbox_product')
                ->whereNull('processed_at')
                ->orderBy('created_at', 'asc')
                ->limit($limit)
                ->get();
        } catch (\Exception $e) {
            Log::error('Error leyendo outbox_product', [
                'error' => $e->getMessage()
            ]);
            return response()->json([
                'ok' => false,
                'error' => 'Error leyendo base de datos',
                'message' => $e->getMessage()
            ], 500);
        }
        
        if ($productos->isEmpty()) {
            return response()->json([
                'ok' => true,
                'message' => 'No hay productos pendientes',
                'taken' => 0,
                'processed' => 0,
                'errors' => 0
            ]);
        }
        
        Log::info('Productos pendientes', ['count' => $productos->count()]);
        
        if ($dryRun) {
            return response()->json([
                'ok' => true,
                'dry_run' => true,
                'taken' => $productos->count(),
                'preview' => $productos->take(5)->map(function($p) {
                    return [
                        'id' => $p->id,
                        'sku' => $p->sku,
                        'nombre' => $p->nombre,
                        'list_price' => $p->list_price
                    ];
                })
            ]);
        }
        
        $processed = 0;
        $errors = 0;
        $errorDetails = [];
        
        foreach ($productos as $prod) {
            try {
                Log::info('Procesando producto', [
                    'id' => $prod->id,
                    'sku' => $prod->sku
                ]);
                
                if (empty($prod->sku) || empty($prod->nombre)) {
                    throw new \Exception("SKU o nombre vacío");
                }
                
                // ⭐ DATOS CON RASTREO ACTIVADO AUTOMÁTICAMENTE
                $productData = [
                    'name' => $prod->nombre,
                    'default_code' => $prod->sku,
                    'is_storable' => true,  // ⭐ CAMPO MÁGICO QUE ACTIVA EL RASTREO
                    'sale_ok' => true,
                    'purchase_ok' => true
                ];
                
                if (!empty($prod->codigo_barra)) {
                    $productData['barcode'] = $prod->codigo_barra;
                }
                
                if (!empty($prod->list_price) && $prod->list_price > 0) {
                    $productData['list_price'] = (float) $prod->list_price;
                }
                
                Log::debug('Datos preparados', $productData);
                
                // Buscar producto existente
                $existing = $this->odoo->execute_kw(
                    'product.template',
                    'search_read',
                    [[['default_code', '=', $prod->sku]]],
                    ['fields' => ['id', 'product_variant_ids']]
                );
                
                if (!empty($existing)) {
                    // ACTUALIZAR
                    $productTmplId = $existing[0]['id'];
                    $productId = $existing[0]['product_variant_ids'][0] ?? null;
                    
                    Log::info('Actualizando producto', [
                        'product_tmpl_id' => $productTmplId
                    ]);
                    
                    $this->odoo->execute_kw(
                        'product.template',
                        'write',
                        [[$productTmplId], $productData],
                        []
                    );
                    
                } else {
                    // CREAR
                    Log::info('Creando producto nuevo con is_storable=true');
                    
                    $productTmplId = $this->odoo->execute_kw(
                        'product.template',
                        'create',
                        [$productData],
                        []
                    );
                    
                    Log::info('Producto creado', [
                        'product_tmpl_id' => $productTmplId
                    ]);
                    
                    // Obtener variante
                    $productInfo = $this->odoo->execute_kw(
                        'product.template',
                        'read',
                        [[$productTmplId]],
                        ['fields' => ['product_variant_ids']]
                    );
                    
                    $productId = $productInfo[0]['product_variant_ids'][0] ?? null;
                }
                
                // Marcar como procesado
                DB::table('outbox_product')
                    ->where('id', $prod->id)
                    ->update([
                        'processed_at' => DB::raw('SYSUTCDATETIME()'),
                        'product_tmpl_id' => $productTmplId ?? null,
                        'product_id' => $productId ?? null,
                        'error_msg' => null
                    ]);
                
                $processed++;
                
                Log::info('Producto sincronizado OK', [
                    'sku' => $prod->sku,
                    'rastreo_activado' => true
                ]);
                
            } catch (\Exception $e) {
                $errors++;
                $errorMsg = substr($e->getMessage(), 0, 1000);
                
                DB::table('outbox_product')
                    ->where('id', $prod->id)
                    ->update(['error_msg' => $errorMsg]);
                
                $errorDetails[] = [
                    'sku' => $prod->sku,
                    'error' => $errorMsg
                ];
                
                Log::error('Error sincronizando producto', [
                    'sku' => $prod->sku,
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        $duration = round((microtime(true) - $startTime) * 1000);
        
        Log::info('=== FIN push-batch productos ===', [
            'taken' => $productos->count(),
            'processed' => $processed,
            'errors' => $errors,
            'duration_ms' => $duration
        ]);
        
        try {
            DB::table('webhook_logs')->insert([
                'fechaUtc' => DB::raw('SYSUTCDATETIME()'),
                'endpoint' => 'api/product/push-batch',
                'method' => 'POST',
                'taken' => $productos->count(),
                'processed' => $processed,
                'errors' => $errors,
                'duration_ms' => $duration
            ]);
        } catch (\Exception $e) {
            Log::warning('Error guardando log', [
                'error' => $e->getMessage()
            ]);
        }
        
        $response = [
            'ok' => true,
            'taken' => $productos->count(),
            'processed' => $processed,
            'errors' => $errors,
            'duration_ms' => $duration
        ];
        
        if (!empty($errorDetails)) {
            $response['error_details'] = $errorDetails;
        }
        
        return response()->json($response);
    }
}