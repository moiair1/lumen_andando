<?php


use Illuminate\Support\Facades\DB;  // ⭐ AGREGAR ESTA LÍNEA

/*
|--------------------------------------------------------------------------
| Application Routes
|--------------------------------------------------------------------------
*/

$router->get('/', function () use ($router) {
    return response()->json([
        'app' => 'Integración Odoo 19',
        'version' => '1.0.0',
        'status' => 'running',
        'lumen_version' => $router->app->version(),
        'endpoints' => [
            'GET /' => 'Esta información',
            'GET /api/health' => 'Health check',
            'GET /api/odoo/test' => 'Test conexión Odoo',
            'POST /api/product/push-batch' => 'Sincronizar productos',
            'POST /api/stock/push-batch' => 'Sincronizar stock',
            'GET /api/stats' => 'Estadísticas',
            'GET /api/pending/products' => 'Productos pendientes',
            'GET /api/pending/stock' => 'Stock pendiente'
        ]
    ]);
});

// Health Check
$router->get('/api/health', function () {
    try {
        \Illuminate\Support\Facades\DB::select('SELECT 1');
        
        return response()->json([
            'ok' => true,
            'status' => 'healthy',
            'database' => 'connected',
            'timestamp' => date('c')
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'status' => 'unhealthy',
            'database' => 'disconnected',
            'error' => $e->getMessage(),
            'timestamp' => date('c')
        ], 500);
    }
});

// Test Odoo
$router->get('/api/odoo/test', function () {
    try {
        $odoo = app(\App\Services\OdooClient::class);
        $info = $odoo->testConnection();
        
        return response()->json([
            'ok' => true,
            'odoo' => $info,
            'timestamp' => date('c')
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
            'timestamp' => date('c')
        ], 500);
    }
});

// Productos
$router->post('/api/product/push-batch', 'OdooProductController@pushBatch');

// Stock
$router->post('/api/stock/push-batch', 'OdooStockController@pushBatch');

// Stats
$router->get('/api/stats', function () {
    try {
        $stats = [
            'productos' => [
                'pendientes' => DB::table('outbox_product')
                    ->whereNull('processed_at')
                    ->count(),
                'procesados_hoy' => DB::table('outbox_product')
                    ->whereNotNull('processed_at')
                    ->whereRaw("CAST(processed_at AS DATE) = CAST(GETDATE() AS DATE)")
                    ->count(),
                'con_error' => DB::table('outbox_product')
                    ->whereNotNull('error_msg')
                    ->count()
            ],
            'stock' => [
                'pendientes' => DB::table('outbox_stock_delta')
                    ->whereNull('processed_at')
                    ->count(),
                'procesados_hoy' => DB::table('outbox_stock_delta')
                    ->whereNotNull('processed_at')
                    ->whereRaw("CAST(processed_at AS DATE) = CAST(GETDATE() AS DATE)")
                    ->count(),
                'con_error' => DB::table('outbox_stock_delta')
                    ->whereNotNull('error_msg')
                    ->count()
            ],
            'logs' => [
                'ultimos_10' => DB::table('webhook_logs')
                    ->orderBy('fechaUtc', 'desc')
                    ->limit(10)
                    ->get(['fechaUtc', 'endpoint', 'taken', 'processed', 'errors', 'duration_ms'])
            ]
        ];
        
        return response()->json([
            'ok' => true,
            'stats' => $stats,
            'timestamp' => date('c')
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
            'timestamp' => date('c')
        ], 500);
    }
});

// Pending Products
$router->get('/api/pending/products', function () {
    try {
        $pending = DB::table('outbox_product')
            ->whereNull('processed_at')
            ->orderBy('created_at', 'asc')
            ->limit(20)
            ->get(['id', 'sku', 'nombre', 'list_price', 'created_at', 'error_msg']);
        
        return response()->json([
            'ok' => true,
            'count' => $pending->count(),
            'items' => $pending,
            'timestamp' => date('c')
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
            'timestamp' => date('c')
        ], 500);
    }
});

// Pending Stock
$router->get('/api/pending/stock', function () {
    try {
        $pending = DB::table('outbox_stock_delta')
            ->whereNull('processed_at')
            ->orderBy('ts_event', 'asc')
            ->limit(20)
            ->get(['id', 'sku_base', 'sucursal', 'qty', 'ts_event', 'error_msg']);
        
        return response()->json([
            'ok' => true,
            'count' => $pending->count(),
            'items' => $pending,
            'timestamp' => date('c')
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage(),
            'timestamp' => date('c')
        ], 500);
    }
});







// En routes/web.php - REEMPLAZAR el endpoint
$router->get('/test-product/{sku}', function($sku) {
    $odoo = app(\App\Services\OdooClient::class);
    
    try {
        // Buscar producto sin especificar campos (traer TODOS)
        $result = $odoo->execute_kw(
            'product.template',
            'search_read',
            [[['default_code', '=', $sku]]],
            ['limit' => 1]
        );
        
        if (empty($result)) {
            return response()->json([
                'ok' => false,
                'message' => 'Producto no encontrado'
            ], 404);
        }
        
        return response()->json([
            'ok' => true,
            'product' => $result[0]
        ], 200, [], JSON_PRETTY_PRINT);
        
    } catch (\Exception $e) {
        return response()->json([
            'ok' => false,
            'error' => $e->getMessage()
        ], 500);
    }
});




// =========================================================
// SINCRONIZACIÓN INVERSA - Ventas desde Odoo
// =========================================================

// Webhook: Recibir ventas desde Odoo (futuro uso)
$router->post('/api/sales/webhook', 'SalesController@receive');
// Procesar ventas pendientes
$router->post('/api/sales/process', 'SalesController@process');
// Consultar ventas pendientes en Odoo
$router->get('/api/odoo/sales/pending', 'SalesController@getPending');
//detecta conflictos
$router->post('/api/stock/detect-conflicts', 'SalesController@detectConflicts');

// Event Sourcing - Nuevos endpoints
$router->post('/api/events/create', 'SalesController@createEvent');
$router->post('/api/events/apply', 'SalesController@aplicarEventos');
$router->post('/api/events/sync-to-odoo', 'SalesController@sincronizarEventos');

// Odoo XML-RPC endpoints
$router->get('/api/odoo/test-connection', 'SalesController@testOdooConnection');
$router->get('/api/odoo/stock/{sku}', 'SalesController@getOdooStock');









// OPTIONS para CORS preflight
$router->options('/{path:.*}', function () {
    return response('', 200)
        ->header('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
        ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization');
});

$router->group(['prefix' => 'api'], function () use ($router) {
    // DASHBOARD API ENDPOINTS
    $router->get('/dashboard/resumen', function () use ($router) {
        $result = app('App\Http\Controllers\DashboardController')->resumen();
        return $result
            ->header('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type');
    });
    
    $router->get('/stock', 'DashboardController@stock');
    $router->get('/historial', 'DashboardController@historial');
    $router->get('/alertas', 'DashboardController@alertas');
    $router->get('/reportes', 'DashboardController@reportes');
    $router->get('/config', 'DashboardController@config');
    
    // ADMIN ACTIONS
    $router->post('/admin/sync-auto-events', 'DashboardController@syncAutoEventsManual');
});