#!/bin/bash
# =====================================================
# Script CRON: Sincronizar Productos a Odoo 19
# Descripción: Llama al endpoint /api/product/push-batch
# Frecuencia: Cada 30 segundos (2 veces por minuto)
# Autor: Sistema de Integración
# Fecha: 2025-10-30
# =====================================================

# Configuración
API_URL="http://localhost:7000/api/product/push-batch"
LOG_FILE="/var/log/odoo-sync/productos.log"
LOCK_FILE="/tmp/odoo-sync-productos.lock"
TIMEOUT=30

# Crear directorio de logs si no existe
mkdir -p "$(dirname "$LOG_FILE")"

# Función de log
log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1" | tee -a "$LOG_FILE"
}

# Verificar si ya hay una instancia ejecutándose
if [ -f "$LOCK_FILE" ]; then
    PID=$(cat "$LOCK_FILE")
    if ps -p "$PID" > /dev/null 2>&1; then
        log "⚠️  Ya hay una sincronización en curso (PID: $PID)"
        exit 1
    else
        log "🧹 Limpiando lock file huérfano"
        rm -f "$LOCK_FILE"
    fi
fi

# Crear lock file
echo $$ > "$LOCK_FILE"

# Trap para limpiar el lock file en caso de error
trap "rm -f $LOCK_FILE" EXIT

# Ejecutar sincronización
log "🚀 Iniciando sincronización de productos..."

RESPONSE=$(curl -s -w "\n%{http_code}" \
    -X POST \
    -H "Content-Type: application/json" \
    -d '{"limit": 100, "dry_run": false}' \
    --max-time $TIMEOUT \
    "$API_URL" 2>&1)

HTTP_CODE=$(echo "$RESPONSE" | tail -n1)
BODY=$(echo "$RESPONSE" | sed '$d')

if [ "$HTTP_CODE" = "200" ]; then
    # Parsear respuesta JSON (requiere jq)
    if command -v jq &> /dev/null; then
        TAKEN=$(echo "$BODY" | jq -r '.taken // 0')
        PROCESSED=$(echo "$BODY" | jq -r '.processed // 0')
        ERRORS=$(echo "$BODY" | jq -r '.errors // 0')
        DURATION=$(echo "$BODY" | jq -r '.duration_ms // 0')
        
        if [ "$TAKEN" -eq 0 ]; then
            log "ℹ️  No hay productos pendientes"
        else
            log "✅ Sincronización exitosa: $PROCESSED/$TAKEN procesados, $ERRORS errores, ${DURATION}ms"
            
            if [ "$ERRORS" -gt 0 ]; then
                log "⚠️  Se encontraron $ERRORS errores durante la sincronización"
                
                # Opcional: Enviar alerta por email si hay muchos errores
                if [ "$ERRORS" -gt 10 ]; then
                    log "🚨 ALERTA: Más de 10 errores detectados"
                    # mail -s "Alerta: Errores en sincronización Odoo" admin@tuempresa.com <<< "Se detectaron $ERRORS errores"
                fi
            fi
        fi
    else
        log "✅ HTTP $HTTP_CODE - Respuesta: ${BODY:0:200}"
    fi
else
    log "❌ Error HTTP $HTTP_CODE"
    log "Respuesta: ${BODY:0:500}"
    exit 1
fi

# Limpiar lock file
rm -f "$LOCK_FILE"

log "✅ Sincronización finalizada"
