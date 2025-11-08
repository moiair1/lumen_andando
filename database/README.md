# 📁 Scripts SQL - Base de Datos IntegracionOdoo

Este directorio contiene los scripts SQL necesarios para agregar la funcionalidad de **sincronización de productos** al sistema existente.

---

## 📋 ORDEN DE EJECUCIÓN

Ejecuta los scripts en este orden:

### **1. Vista de Productos**
```sql
-- Archivo: 01_vista_productos_odoo.sql
-- Descripción: Crea la vista ext.vw_productos_odoo
-- Tiempo: ~1 segundo
-- Pre-requisito: Base IntegracionOdoo debe existir
```

**Ejecutar:**
```bash
sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P Idm123456 -d IntegracionOdoo -i 01_vista_productos_odoo.sql
```

**O desde SSMS:**
- Abrir SQL Server Management Studio
- Conectar a: EQUIPO-SERVICE,1436
- Abrir archivo: 01_vista_productos_odoo.sql
- Ejecutar (F5)

---

### **2. Stored Procedure**
```sql
-- Archivo: 02_sp_job_diff_productos.sql
-- Descripción: Crea sp_job_diff_productos para detectar cambios
-- Tiempo: ~1 segundo
-- Pre-requisito: Vista vw_productos_odoo debe existir
```

**Ejecutar:**
```bash
sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P Idm123456 -d IntegracionOdoo -i 02_sp_job_diff_productos.sql
```

---

### **3. SQL Server Agent Job**
```sql
-- Archivo: 03_job_sql_agent_productos.sql
-- Descripción: Crea job para ejecutar SP cada 1 minuto
-- Tiempo: ~2 segundos
-- Pre-requisito: SP sp_job_diff_productos debe existir
-- Nota: Requiere permisos de SQL Server Agent
```

**Ejecutar:**
```bash
sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P Idm123456 -d msdb -i 03_job_sql_agent_productos.sql
```

**⚠️ IMPORTANTE:** Este script se ejecuta en la base **msdb**, no en IntegracionOdoo.

---

## ✅ VERIFICACIÓN

Después de ejecutar los scripts, verifica:

### **1. Vista creada:**
```sql
USE IntegracionOdoo;

-- Ver productos disponibles
SELECT COUNT(*) AS total_productos
FROM ext.vw_productos_odoo;

-- Ver ejemplos
SELECT TOP 5 
    sku, 
    nombre, 
    list_price
FROM ext.vw_productos_odoo
ORDER BY fechaModificacion DESC;
```

### **2. Stored Procedure funcionando:**
```sql
USE IntegracionOdoo;

-- Ejecutar manualmente
EXEC dbo.sp_job_diff_productos;

-- Ver productos agregados a la cola
SELECT TOP 10
    sku,
    nombre,
    list_price,
    created_at,
    processed_at
FROM dbo.outbox_product
WHERE processed_at IS NULL
ORDER BY created_at DESC;
```

### **3. Job configurado:**
```sql
USE msdb;

-- Ver job creado
SELECT 
    name,
    enabled,
    description,
    date_created
FROM sysjobs
WHERE name = 'Odoo_DetectarProductosNuevos';

-- Ver historial de ejecuciones
SELECT TOP 10
    CONVERT(VARCHAR(20), 
        CAST(run_date AS CHAR(8)), 
        120) + ' ' + 
    STUFF(STUFF(RIGHT('000000' + CAST(run_time AS VARCHAR(6)), 6), 5, 0, ':'), 3, 0, ':') AS execution_time,
    CASE run_status
        WHEN 0 THEN '❌ Failed'
        WHEN 1 THEN '✅ Succeeded'
        WHEN 2 THEN '⏸️ Retry'
        WHEN 3 THEN '🚫 Canceled'
    END AS status,
    run_duration AS duration_seconds,
    message
FROM msdb.dbo.sysjobhistory
WHERE job_id = (
    SELECT job_id 
    FROM msdb.dbo.sysjobs 
    WHERE name = 'Odoo_DetectarProductosNuevos'
)
AND step_id = 1  -- Solo el step principal
ORDER BY run_date DESC, run_time DESC;
```

---

## 🔧 GESTIÓN DEL JOB

### **Iniciar manualmente:**
```sql
EXEC msdb.dbo.sp_start_job @job_name = 'Odoo_DetectarProductosNuevos';
```

### **Detener:**
```sql
EXEC msdb.dbo.sp_stop_job @job_name = 'Odoo_DetectarProductosNuevos';
```

### **Deshabilitar (sin eliminar):**
```sql
EXEC msdb.dbo.sp_update_job 
    @job_name = 'Odoo_DetectarProductosNuevos', 
    @enabled = 0;
```

### **Habilitar:**
```sql
EXEC msdb.dbo.sp_update_job 
    @job_name = 'Odoo_DetectarProductosNuevos', 
    @enabled = 1;
```

### **Eliminar job:**
```sql
EXEC msdb.dbo.sp_delete_job 
    @job_name = 'Odoo_DetectarProductosNuevos';
```

---

## 📊 MONITOREO

### **Ver productos pendientes:**
```sql
SELECT 
    COUNT(*) AS productos_pendientes
FROM IntegracionOdoo.dbo.outbox_product
WHERE processed_at IS NULL;
```

### **Ver productos con error:**
```sql
SELECT 
    sku,
    nombre,
    error_msg,
    created_at
FROM IntegracionOdoo.dbo.outbox_product
WHERE error_msg IS NOT NULL
ORDER BY created_at DESC;
```

### **Ver últimos logs:**
```sql
SELECT TOP 20
    fechaUtc,
    endpoint,
    method,
    taken,
    processed,
    errors,
    duration_ms
FROM IntegracionOdoo.dbo.webhook_logs
WHERE endpoint = 'sp_job_diff_productos'
ORDER BY fechaUtc DESC;
```

---

## 🚨 TROUBLESHOOTING

### **Problema: Job no se ejecuta**

**Verificar SQL Server Agent:**
```sql
-- Ver estado del servicio
EXEC xp_servicecontrol 'QueryState', 'SQLServerAGENT';

-- Si está detenido, iniciarlo (requiere permisos de Windows)
-- Usar: Services.msc → SQL Server Agent → Start
```

### **Problema: SP lanza error**

**Ver error detallado:**
```sql
SELECT TOP 5
    fechaUtc,
    detalleError
FROM IntegracionOdoo.dbo.webhook_logs
WHERE endpoint = 'sp_job_diff_productos'
  AND errors > 0
ORDER BY fechaUtc DESC;
```

### **Problema: No detecta productos nuevos**

**Verificar vista:**
```sql
-- ¿La vista devuelve datos?
SELECT COUNT(*) FROM ext.vw_productos_odoo;

-- ¿Los productos cumplen los filtros?
SELECT 
    I.codigo,
    I.estado,
    I.actualizaStock,
    PR.numero AS numeroProveedor
FROM Gestion.dbo.invItem I
INNER JOIN Gestion.dbo.baseRol PR ON I.idProveedorDefecto = PR.id
WHERE I.codigo = 'TU_SKU_AQUI';
```

---

## 📝 NOTAS IMPORTANTES

1. **Permisos necesarios:**
   - Usuario `sa` o rol `sysadmin`
   - SQL Server Agent debe estar iniciado
   - Acceso a bases: IntegracionOdoo, Gestion, msdb

2. **Tabla outbox_product:**
   - Ya existe en tu base de datos
   - No la modificamos, solo insertamos datos

3. **Frecuencia:**
   - Job ejecuta cada 1 minuto
   - Puedes cambiar en: 03_job_sql_agent_productos.sql
   - Línea: `@freq_subday_interval = 1`

4. **Limpieza automática:**
   - SP elimina registros con error > 7 días
   - Ver en: 02_sp_job_diff_productos.sql
   - Paso 3 del procedimiento

---

## 📞 SOPORTE

Si tienes problemas, revisa:
1. Logs en `webhook_logs`
2. Historial del job en `msdb.dbo.sysjobhistory`
3. Productos en `outbox_product` con `error_msg`

**Logs detallados:**
```sql
-- Ver últimos 50 logs del sistema
SELECT TOP 50 *
FROM IntegracionOdoo.dbo.webhook_logs
ORDER BY fechaUtc DESC;
```
