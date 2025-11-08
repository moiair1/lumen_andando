# ⚡ GUÍA RÁPIDA - Inicio en 5 Minutos

Esta guía te permite poner en marcha el sistema de sincronización en **menos de 5 minutos**.

---

## 📋 Pre-requisitos

Antes de comenzar, asegúrate de tener:

- ✅ SQL Server con bases `Gestion` e `IntegracionOdoo`
- ✅ PHP 8.1+ con extensión `sqlsrv`
- ✅ Composer instalado
- ✅ Odoo 19 funcionando
- ✅ API Key de Odoo

---

## 🚀 Paso 1: Configurar Proyecto (1 minuto)

```bash
# Ir al directorio del proyecto
cd integracion-odoo19

# Instalar dependencias
composer install

# Copiar configuración
cp .env.example .env

# Editar configuración
nano .env
```

**Configurar mínimo:**
```env
# SQL Server
DB_HOST=EQUIPO-SERVICE
DB_PORT=1436
DB_USERNAME=sa
DB_PASSWORD=TU_PASSWORD

# Odoo
ODOO_URL=http://192.168.193.97:8069
ODOO_DB=erpcentral
ODOO_UID=2
ODOO_API_KEY=TU_API_KEY
```

Guardar y salir (Ctrl+X, Y, Enter).

---

## 🗄️ Paso 2: Ejecutar Scripts SQL (2 minutos)

**Opción A: Desde SSMS (SQL Server Management Studio)**

1. Abrir SSMS
2. Conectar a: `EQUIPO-SERVICE,1436`
3. Ejecutar en orden:
   - `database/01_vista_productos_odoo.sql`
   - `database/02_sp_job_diff_productos.sql`
   - `database/03_job_sql_agent_productos.sql` (cambiar a base `msdb`)

**Opción B: Desde línea de comandos**

```bash
cd database

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d IntegracionOdoo -i 01_vista_productos_odoo.sql

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d IntegracionOdoo -i 02_sp_job_diff_productos.sql

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d msdb -i 03_job_sql_agent_productos.sql
```

---

## ✅ Paso 3: Verificar Instalación (1 minuto)

```sql
-- 1. Verificar vista
USE IntegracionOdoo;
SELECT COUNT(*) AS total_productos FROM ext.vw_productos_odoo;
-- Debe devolver > 0

-- 2. Verificar SP
EXEC dbo.sp_job_diff_productos;
-- Debe devolver productos_nuevos > 0

-- 3. Verificar cola
SELECT TOP 5 * FROM dbo.outbox_product WHERE processed_at IS NULL;
-- Debe mostrar productos pendientes

-- 4. Verificar job
USE msdb;
SELECT name, enabled FROM sysjobs WHERE name = 'Odoo_DetectarProductosNuevos';
-- Debe mostrar: enabled = 1
```

---

## 🚀 Paso 4: Iniciar API (30 segundos)

```bash
# En el directorio del proyecto
php -S localhost:7000 -t public/
```

**Verificar:**
```bash
curl http://localhost:7000/api/health
```

**Debe responder:**
```json
{
  "ok": true,
  "status": "healthy",
  "database": "connected"
}
```

---

## 🧪 Paso 5: Probar Sincronización (30 segundos)

```bash
# Modo simulación (no aplica cambios)
curl -X POST http://localhost:7000/api/product/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 5, "dry_run": true}'
```

**Debe responder:**
```json
{
  "ok": true,
  "dry_run": true,
  "taken": 5,
  "preview": [...]
}
```

**Si todo está OK, sincronización REAL:**
```bash
curl -X POST http://localhost:7000/api/product/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 10, "dry_run": false}'
```

**Debe responder:**
```json
{
  "ok": true,
  "taken": 10,
  "processed": 10,
  "errors": 0,
  "duration_ms": 1234
}
```

---

## ✅ ¡LISTO!

El sistema está funcionando. Ahora:

### Verificar en Odoo

1. Ir a: **Inventario → Productos**
2. Buscar por SKU
3. Verificar que el producto existe
4. Ir a tab "Inventario"
5. Verificar que "Rastrear inventario" está marcado ✅

### Configurar CRON (Opcional)

Si quieres automatizar:

```bash
sudo ./scripts/install_cron.sh
```

Esto configurará:
- Productos: cada 30 segundos
- Stock: cada 5 minutos

---

## 📊 Monitoreo

Ver logs en tiempo real:

```bash
# Logs de Lumen
tail -f storage/logs/lumen.log

# Logs de CRON (si instalaste)
tail -f /var/log/odoo-sync/productos.log
```

Ver estadísticas:

```bash
curl http://localhost:7000/api/stats | jq '.'
```

---

## 🚨 Troubleshooting Rápido

### API no responde

```bash
# Ver logs
tail -f storage/logs/lumen.log

# Verificar permisos
chmod -R 777 storage/ bootstrap/cache/
```

### Productos no se sincronizan

```sql
-- Ver productos pendientes
SELECT TOP 10 * FROM IntegracionOdoo.dbo.outbox_product 
WHERE processed_at IS NULL;

-- Ver errores
SELECT * FROM IntegracionOdoo.dbo.outbox_product 
WHERE error_msg IS NOT NULL;
```

### Job no se ejecuta

```sql
-- Verificar SQL Server Agent
EXEC xp_servicecontrol 'QueryState', 'SQLServerAGENT';
-- Debe devolver: Running.

-- Si está detenido, iniciarlo desde Services.msc
```

---

## 📚 Siguiente Paso

Lee la documentación completa:

- `README.md` - Documentación general
- `docs/ODOO19.md` - Específico de Odoo 19
- `docs/INSTALACION.md` - Instalación detallada
- `database/README.md` - Scripts SQL

---

## 🎉 ¡Éxito!

Tu sistema de sincronización está funcionando.

**Próximos pasos:**
1. Configurar CRON para automatizar
2. Monitorear logs regularmente
3. Ajustar frecuencias según necesidad
4. Configurar alertas (opcional)

---

**¿Problemas?** Consulta `docs/TROUBLESHOOTING.md`
