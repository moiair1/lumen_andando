#!/bin/bash
# =====================================================
# Script: Test API de Productos
# Descripción: Prueba el endpoint de sincronización
# Autor: Sistema de Integración
# Fecha: 2025-10-30
# =====================================================

API_URL="http://localhost:7000"
COLOR_GREEN='\033[0;32m'
COLOR_RED='\033[0;31m'
COLOR_YELLOW='\033[1;33m'
COLOR_BLUE='\033[0;34m'
COLOR_RESET='\033[0m'

echo "========================================"
echo "   TEST API - SINCRONIZACIÓN PRODUCTOS"
echo "========================================"
echo ""

# Verificar que jq está instalado
if ! command -v jq &> /dev/null; then
    echo -e "${COLOR_YELLOW}⚠️  jq no está instalado. Se mostrará JSON sin formato.${COLOR_RESET}"
    echo "   Para instalar: sudo apt-get install jq"
    echo ""
fi

# Función para hacer request
test_endpoint() {
    local method=$1
    local endpoint=$2
    local data=$3
    local description=$4
    
    echo -e "${COLOR_BLUE}════════════════════════════════════════${COLOR_RESET}"
    echo -e "${COLOR_BLUE}TEST: $description${COLOR_RESET}"
    echo -e "${COLOR_BLUE}════════════════════════════════════════${COLOR_RESET}"
    echo "Endpoint: $method $endpoint"
    if [ -n "$data" ]; then
        echo "Payload: $data"
    fi
    echo ""
    
    if [ "$method" = "GET" ]; then
        RESPONSE=$(curl -s -w "\n%{http_code}" "$API_URL$endpoint")
    else
        RESPONSE=$(curl -s -w "\n%{http_code}" \
            -X "$method" \
            -H "Content-Type: application/json" \
            -d "$data" \
            "$API_URL$endpoint")
    fi
    
    HTTP_CODE=$(echo "$RESPONSE" | tail -n1)
    BODY=$(echo "$RESPONSE" | sed '$d')
    
    echo "HTTP Status: $HTTP_CODE"
    echo ""
    echo "Respuesta:"
    
    if command -v jq &> /dev/null; then
        echo "$BODY" | jq '.'
    else
        echo "$BODY"
    fi
    
    echo ""
    
    if [ "$HTTP_CODE" = "200" ]; then
        echo -e "${COLOR_GREEN}✅ Test exitoso${COLOR_RESET}"
    else
        echo -e "${COLOR_RED}❌ Test falló${COLOR_RESET}"
    fi
    
    echo ""
    echo ""
}

# =====================================================
# 1. Health Check
# =====================================================
test_endpoint "GET" "/api/health" "" "Health Check"

# =====================================================
# 2. Ver productos pendientes
# =====================================================
test_endpoint "GET" "/api/pending/products" "" "Productos Pendientes"

# =====================================================
# 3. Modo DRY_RUN (simulación)
# =====================================================
test_endpoint "POST" "/api/product/push-batch" \
    '{"limit": 5, "dry_run": true}' \
    "Sincronización en modo DRY_RUN (simulación)"

# =====================================================
# 4. Pregunta al usuario si quiere ejecutar REAL
# =====================================================
echo -e "${COLOR_YELLOW}⚠️  ATENCIÓN${COLOR_RESET}"
echo "¿Deseas ejecutar la sincronización REAL de productos?"
echo "Esto enviará productos a Odoo 19."
echo ""
read -p "Continuar? (s/n): " -n 1 -r
echo ""

if [[ $REPLY =~ ^[Ss]$ ]]; then
    echo ""
    test_endpoint "POST" "/api/product/push-batch" \
        '{"limit": 10, "dry_run": false}' \
        "Sincronización REAL de productos"
else
    echo -e "${COLOR_YELLOW}⏸️  Sincronización real omitida${COLOR_RESET}"
    echo ""
fi

# =====================================================
# 5. Ver estadísticas
# =====================================================
test_endpoint "GET" "/api/stats" "" "Estadísticas del Sistema"

# =====================================================
# FIN
# =====================================================
echo "========================================"
echo "   TESTS COMPLETADOS"
echo "========================================"
echo ""
echo "📊 Para ver logs detallados:"
echo "   tail -f storage/logs/lumen.log"
echo ""
echo "🗄️  Para verificar en SQL Server:"
echo "   SELECT TOP 10 * FROM IntegracionOdoo.dbo.outbox_product WHERE processed_at IS NULL;"
echo "   SELECT TOP 10 * FROM IntegracionOdoo.dbo.webhook_logs ORDER BY fechaUtc DESC;"
echo ""
