<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function resumen()
    {
        try {
            $stock_por_sucursal = DB::table('stock_espejo')
                ->select('sucursal', DB::raw('SUM(CAST(stock as INT)) as total'))
                ->groupBy('sucursal')
                ->get()
                ->keyBy('sucursal')
                ->map(function($item) { return (int)$item->total; })
                ->toArray();

            $total_stock = array_sum($stock_por_sucursal);

            $top_5_vendidos = DB::table('eventos_stock')
                ->select('sku', 'tipo', DB::raw('COUNT(*) as vendidas'))
                ->where('tipo', 'VENTA')
                ->where('timestamp', '>=', Carbon::now()->startOfDay())
                ->groupBy('sku', 'tipo')
                ->orderByDesc('vendidas')
                ->limit(5)
                ->get();

            $bajo_stock = DB::table('stock_espejo')
                ->select('sku_base as sku', DB::raw('SUM(stock) as cantidad'))
                ->groupBy('sku_base')
                ->having(DB::raw('SUM(stock)'), '<', 10)
                ->orderBy('cantidad')
                ->limit(5)
                ->get();

            $ultimas_transacciones = DB::table('eventos_stock')
                ->select('id', 'sku', 'sucursal', 'qty', 'usuario', 'estado', 'timestamp')
                ->orderByDesc('timestamp')
                ->limit(5)
                ->get();

            $eventos_pendientes = DB::table('eventos_stock')
                ->where('estado', 'PENDIENTE')
                ->count();
            $eventos_error = DB::table('sync_fallidas')
                ->where('resuelta', 0)
                ->count();
            $ultima_sync = DB::table('sync_log')
                ->orderByDesc('ejecutado_en')
                ->first();

            return response()->json([
                'ok' => true,
                'data' => [
                    'estado_general' => $eventos_error === 0 ? 'OK' : 'WARNING',
                    'stock_por_sucursal' => $stock_por_sucursal,
                    'stock_total' => $total_stock,
                    'top_5_vendidos' => $top_5_vendidos,
                    'bajo_stock' => $bajo_stock,
                    'ultimas_transacciones' => $ultimas_transacciones,
                    'estado_sincronizacion' => [
                        'eventos_pendientes' => $eventos_pendientes,
                        'eventos_error' => $eventos_error,
                        'ultima_sync' => $ultima_sync?->ejecutado_en ?? null,
                    ]
                ]
            ])->header('Access-Control-Allow-Origin', '*')
              ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
              ->header('Access-Control-Allow-Headers', 'Content-Type');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function stock(Request $request)
    {
        try {
            $query = DB::table('stock_espejo')
                ->select('sku_base as sku', 'sucursal', 'stock')
                ->orderBy('sku_base');

            if ($request->has('sku') && $request->sku) {
                $query->where('sku_base', 'like', '%' . $request->sku . '%');
            }
            if ($request->has('sucursal') && $request->sucursal) {
                $query->where('sucursal', $request->sucursal);
            }

            $page = $request->get('page', 1);
            $limit = $request->get('limit', 50);
            $skip = ($page - 1) * $limit;

            $total = $query->count();
            $data = $query->skip($skip)->limit($limit)->get();

            return response()->json([
                'ok' => true,
                'data' => $data,
                'total' => $total,
                'page' => $page,
                'limit' => $limit
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function historial(Request $request)
    {
        try {
            $query = DB::table('eventos_stock')->select('*');

            if ($request->has('fecha_desde') && $request->fecha_desde) {
                $query->where('timestamp', '>=', $request->fecha_desde . ' 00:00:00');
            }
            if ($request->has('fecha_hasta') && $request->fecha_hasta) {
                $query->where('timestamp', '<=', $request->fecha_hasta . ' 23:59:59');
            }
            if ($request->has('sucursal') && $request->sucursal) {
                $query->where('sucursal', $request->sucursal);
            }
            if ($request->has('sku') && $request->sku) {
                $query->where('sku', 'like', '%' . $request->sku . '%');
            }

            $total = $query->count();
            $data = $query->orderByDesc('timestamp')->get();

            return response()->json([
                'ok' => true,
                'data' => $data,
                'total' => $total
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function alertas()
    {
        try {
            $alertas = [];

            $stock_negativo = DB::table('stock_espejo')
                ->where('stock', '<', 0)
                ->get();

            foreach ($stock_negativo as $item) {
                $alertas[] = [
                    'id' => 'alert-' . $item->sku_base . '-neg',
                    'tipo' => 'NEGATIVO',
                    'sku' => $item->sku_base,
                    'severidad' => 'CRÍTICO',
                    'mensaje' => 'Stock negativo: ' . $item->sku_base,
                    'generada_en' => Carbon::now()->toIso8601String(),
                ];
            }

            return response()->json([
                'ok' => true,
                'data' => $alertas,
                'total' => count($alertas)
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function reportes(Request $request)
    {
        try {
            $tipo = $request->get('tipo', 'ventas_por_dia');
            $datos = [];

            switch ($tipo) {
                case 'ventas_por_dia':
                    $datos = DB::table('eventos_stock')
                        ->select(DB::raw('DATE(timestamp) as fecha'), DB::raw('COUNT(*) as cantidad'))
                        ->where('tipo', 'VENTA')
                        ->groupBy(DB::raw('DATE(timestamp)'))
                        ->orderBy('fecha')
                        ->get()
                        ->toArray();
                    break;
            }

            return response()->json([
                'ok' => true,
                'tipo' => $tipo,
                'datos' => $datos
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function config()
    {
        try {
            return response()->json([
                'ok' => true,
                'data' => [
                    'skus_configurados' => DB::table('sku_map')->count(),
                ]
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    public function syncAutoEventsManual(Request $request)
    {
        try {
            return response()->json([
                'ok' => true,
                'message' => 'Sincronización iniciada',
                'eventos_procesados' => 0,
            ])->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*');
        }
    }
}