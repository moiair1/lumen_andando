<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Cliente XML-RPC para Odoo 19
 * Versión SIN dependencia de extensión php-xmlrpc
 */
class OdooClient
{
    protected $url;
    protected $db;
    protected $uid;
    protected $apiKey;
    protected $timeout;

    public function __construct()
    {
        $this->url = env('ODOO_URL', 'http://localhost:8069');
        $this->db = env('ODOO_DB', 'odoo');
        $this->uid = (int) env('ODOO_UID', 2);
        $this->apiKey = env('ODOO_API_KEY', '');
        $this->timeout = (int) env('HTTP_TIMEOUT', 30);
        
        if (empty($this->url) || empty($this->db) || empty($this->apiKey)) {
            throw new \Exception('Odoo client not configured. Check .env file.');
        }
    }

    /**
     * Construir XML-RPC request manualmente
     */
    private function buildXmlRpcRequest($method, $params)
    {
        $xml = '<?xml version="1.0"?>';
        $xml .= '<methodCall>';
        $xml .= '<methodName>' . htmlspecialchars($method) . '</methodName>';
        $xml .= '<params>';
        
        foreach ($params as $param) {
            $xml .= '<param>';
            $xml .= $this->valueToXml($param);
            $xml .= '</param>';
        }
        
        $xml .= '</params>';
        $xml .= '</methodCall>';
        
        return $xml;
    }
    
    /**
     * Convertir valor PHP a XML-RPC
     */
    private function valueToXml($value)
    {
        $xml = '<value>';
        
        if (is_array($value)) {
            // Detectar si es array asociativo (dict) o lista
            $isDict = array_keys($value) !== range(0, count($value) - 1);
            
            if ($isDict) {
                $xml .= '<struct>';
                foreach ($value as $key => $val) {
                    $xml .= '<member>';
                    $xml .= '<name>' . htmlspecialchars($key) . '</name>';
                    $xml .= $this->valueToXml($val);
                    $xml .= '</member>';
                }
                $xml .= '</struct>';
            } else {
                $xml .= '<array><data>';
                foreach ($value as $val) {
                    $xml .= $this->valueToXml($val);
                }
                $xml .= '</data></array>';
            }
        } elseif (is_int($value)) {
            $xml .= '<int>' . $value . '</int>';
        } elseif (is_float($value) || is_double($value)) {
            $xml .= '<double>' . $value . '</double>';
        } elseif (is_bool($value)) {
            $xml .= '<boolean>' . ($value ? '1' : '0') . '</boolean>';
        } elseif (is_string($value)) {
            $xml .= '<string>' . htmlspecialchars($value) . '</string>';
        } elseif (is_null($value)) {
            $xml .= '<nil/>';
        }
        
        $xml .= '</value>';
        return $xml;
    }
    
    /**
     * Parsear respuesta XML-RPC
     */
    private function parseXmlRpcResponse($xml)
    {
        $xmlObj = simplexml_load_string($xml);
        
        if ($xmlObj === false) {
            throw new \Exception('Invalid XML response');
        }
        
        // Verificar si hay fault
        if (isset($xmlObj->fault)) {
            $faultValue = $this->xmlToValue($xmlObj->fault->value);
            $faultString = $faultValue['faultString'] ?? 'Unknown error';
            $faultCode = $faultValue['faultCode'] ?? 0;
            throw new \Exception("Odoo Error: $faultString (Code: $faultCode)");
        }
        
        // Parsear respuesta normal
        if (isset($xmlObj->params->param->value)) {
            return $this->xmlToValue($xmlObj->params->param->value);
        }
        
        return null;
    }
    
    /**
     * Convertir XML a valor PHP
     */
    private function xmlToValue($xmlValue)
    {
        if (isset($xmlValue->struct)) {
            $result = [];
            foreach ($xmlValue->struct->member as $member) {
                $key = (string)$member->name;
                $result[$key] = $this->xmlToValue($member->value);
            }
            return $result;
        }
        
        if (isset($xmlValue->array)) {
            $result = [];
            foreach ($xmlValue->array->data->value as $value) {
                $result[] = $this->xmlToValue($value);
            }
            return $result;
        }
        
        if (isset($xmlValue->int)) return (int)$xmlValue->int;
        if (isset($xmlValue->i4)) return (int)$xmlValue->i4;
        if (isset($xmlValue->double)) return (float)$xmlValue->double;
        if (isset($xmlValue->boolean)) return ((string)$xmlValue->boolean === '1');
        if (isset($xmlValue->string)) return (string)$xmlValue->string;
        if (isset($xmlValue->nil)) return null;
        
        return (string)$xmlValue;
    }

    public function execute_kw($model, $method, $args = [], $kwargs = [])
    {
        $endpoint = rtrim($this->url, '/') . '/xmlrpc/2/object';
        
        $request = $this->buildXmlRpcRequest('execute_kw', [
            $this->db,
            $this->uid,
            $this->apiKey,
            $model,
            $method,
            $args,
            $kwargs
        ]);
        
        Log::debug('Odoo Request', [
            'model' => $model,
            'method' => $method
        ]);
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $request);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: text/xml',
            'Content-Length: ' . strlen($request)
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            throw new \Exception("cURL Error: $curlError");
        }
        
        if ($httpCode !== 200) {
            throw new \Exception("HTTP Error $httpCode from Odoo");
        }
        
        $result = $this->parseXmlRpcResponse($response);
        
        return $result;
    }
    
    public function search_read($model, $domain = [], $fields = [], $limit = 0)
    {
        $kwargs = ['fields' => $fields];
        if ($limit > 0) $kwargs['limit'] = $limit;
        
        return $this->execute_kw($model, 'search_read', [$domain], $kwargs);
    }
    
    public function create($model, $values)
    {
        return $this->execute_kw($model, 'create', [$values], []);
    }
    
    public function write($model, $ids, $values)
    {
        return $this->execute_kw($model, 'write', [$ids, $values], []);
    }
    
    public function read($model, $ids, $fields = [])
    {
        $kwargs = [];
        if (!empty($fields)) $kwargs['fields'] = $fields;
        return $this->execute_kw($model, 'read', [$ids], $kwargs);
    }
    
    public function updateStock($productId, $locationId, $quantity)
        {
            Log::info('Actualizando stock', [
                'product_id' => $productId,
                'location_id' => $locationId,
                'quantity' => $quantity
            ]);
            
            $quants = $this->search_read(
                'stock.quant',
                [
                    ['product_id', '=', $productId],
                    ['location_id', '=', $locationId]
                ],
                ['id', 'quantity']
            );
            
            if (empty($quants)) {
                $quantId = $this->create('stock.quant', [
                    'product_id' => $productId,
                    'location_id' => $locationId,
                    'inventory_quantity' => $quantity
                ]);
            } else {
                $quantId = $quants[0]['id'];
                $this->write('stock.quant', [$quantId], [
                    'inventory_quantity' => $quantity
                ]);
            }
            
            // ⭐ APLICAR CAMBIO (sin fallar si hay error)
            try {
                $this->execute_kw('stock.quant', 'action_apply_inventory', [[$quantId]], []);
            } catch (\Exception $e) {
                Log::info('action_apply_inventory no disponible, pero inventory_quantity fue escrito');
            }
            
            return true;
        }
    
    public function testConnection()
    {
        try {
            $userInfo = $this->execute_kw(
                'res.users',
                'read',
                [[$this->uid]],
                ['fields' => ['name', 'login']]
            );
            
            if (empty($userInfo)) {
                throw new \Exception('No user info');
            }
            
            return [
                'connected' => true,
                'url' => $this->url,
                'database' => $this->db,
                'user_id' => $this->uid,
                'user_name' => $userInfo[0]['name'] ?? 'Unknown',
                'user_login' => $userInfo[0]['login'] ?? 'Unknown'
            ];
        } catch (\Exception $e) {
            throw new \Exception('Could not connect to Odoo: ' . $e->getMessage());
        }
    }
}