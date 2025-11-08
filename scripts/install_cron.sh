#!/bin/bash
# =====================================================
# Script: Instalar CRON Jobs para Odoo
# Descripción: Configura crontab para sincronización
# Autor: Sistema de Integración
# Fecha: 2025-10-30
# =====================================================

echo "=================================================="
echo "   INSTALACIÓN DE CRON JOBS - ODOO SYNC"
echo "=================================================="
echo ""

# Verificar que se ejecuta como root o con sudo
if [ "$EUID" -ne 0 ]; then 
    echo "❌ Este script debe ejecutarse como root o con sudo"
    echo "   Ejecuta: sudo $0"
    exit 1
fi

# Directorio del proyecto
SCRIPT_DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"

echo "📁 Directorio del proyecto: $PROJECT_DIR"
echo ""

# Dar permisos de ejecución a los scripts
echo "🔧 Configurando permisos de ejecución..."
chmod +x "$SCRIPT_DIR/cron_sync_productos.sh"
chmod +x "$SCRIPT_DIR/cron_sync_stock.sh" 2>/dev/null || true

# Crear directorio de logs
echo "📝 Creando directorio de logs..."
mkdir -p /var/log/odoo-sync
chown www-data:www-data /var/log/odoo-sync

# Backup del crontab actual
echo "💾 Haciendo backup del crontab actual..."
BACKUP_FILE="/tmp/crontab_backup_$(date +%Y%m%d_%H%M%S).txt"
crontab -u www-data -l > "$BACKUP_FILE" 2>/dev/null || true
echo "   Backup guardado en: $BACKUP_FILE"

# Crear archivo temporal con las nuevas tareas
CRON_TEMP="/tmp/odoo_cron_temp.txt"

# Mantener cron existente (si hay)
crontab -u www-data -l > "$CRON_TEMP" 2>/dev/null || true

# Eliminar entradas antiguas de odoo-sync si existen
sed -i '/odoo-sync/d' "$CRON_TEMP"
sed -i '/cron_sync_productos/d' "$CRON_TEMP"
sed -i '/cron_sync_stock/d' "$CRON_TEMP"

# Agregar nuevas entradas
echo "" >> "$CRON_TEMP"
echo "# ========================================" >> "$CRON_TEMP"
echo "# Sincronización Odoo 19" >> "$CRON_TEMP"
echo "# Generado: $(date)" >> "$CRON_TEMP"
echo "# ========================================" >> "$CRON_TEMP"
echo "" >> "$CRON_TEMP"
echo "# Sincronizar PRODUCTOS cada 30 segundos (2 veces por minuto)" >> "$CRON_TEMP"
echo "* * * * * sleep 0  && $SCRIPT_DIR/cron_sync_productos.sh >/dev/null 2>&1" >> "$CRON_TEMP"
echo "* * * * * sleep 30 && $SCRIPT_DIR/cron_sync_productos.sh >/dev/null 2>&1" >> "$CRON_TEMP"
echo "" >> "$CRON_TEMP"
echo "# Sincronizar STOCK cada 5 minutos" >> "$CRON_TEMP"
echo "*/5 * * * * $SCRIPT_DIR/cron_sync_stock.sh >/dev/null 2>&1" >> "$CRON_TEMP"
echo "" >> "$CRON_TEMP"

# Instalar nuevo crontab
echo "📅 Instalando nuevas tareas en crontab..."
crontab -u www-data "$CRON_TEMP"

# Verificar instalación
echo ""
echo "✅ Tareas CRON instaladas correctamente"
echo ""
echo "📋 Tareas configuradas:"
echo "----------------------------------------"
crontab -u www-data -l | grep -A 2 "Sincronización Odoo"
echo "----------------------------------------"
echo ""

# Limpiar archivos temporales
rm -f "$CRON_TEMP"

echo "🎉 INSTALACIÓN COMPLETADA"
echo ""
echo "📊 Para verificar logs:"
echo "   tail -f /var/log/odoo-sync/productos.log"
echo "   tail -f /var/log/odoo-sync/stock.log"
echo ""
echo "🔍 Para ver el crontab:"
echo "   crontab -u www-data -l"
echo ""
echo "⏸️  Para detener temporalmente:"
echo "   sudo systemctl stop cron"
echo ""
echo "▶️  Para reanudar:"
echo "   sudo systemctl start cron"
echo ""
echo "❌ Para desinstalar:"
echo "   crontab -u www-data -r"
echo "   (Restaurar backup: crontab -u www-data $BACKUP_FILE)"
echo ""
