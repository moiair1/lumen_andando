-- =====================================================
-- SQL Server Agent Job: Detectar Productos Nuevos
-- Descripción: Ejecuta sp_job_diff_productos cada 1 min
-- Autor: Sistema de Integración
-- Fecha: 2025-10-30
-- =====================================================

USE msdb;
GO

-- =====================================================
-- PASO 1: Eliminar job si existe
-- =====================================================
IF EXISTS (
    SELECT 1 
    FROM msdb.dbo.sysjobs 
    WHERE name = N'Odoo_DetectarProductosNuevos'
)
BEGIN
    PRINT 'Eliminando job existente...';
    EXEC msdb.dbo.sp_delete_job 
        @job_name = N'Odoo_DetectarProductosNuevos';
END;
GO

-- =====================================================
-- PASO 2: Crear el Job
-- =====================================================
DECLARE @jobId BINARY(16);

EXEC msdb.dbo.sp_add_job
    @job_name = N'Odoo_DetectarProductosNuevos',
    @enabled = 1,
    @description = N'Detecta productos nuevos o modificados cada 1 minuto y los agrega a outbox_product',
    @category_name = N'[Uncategorized (Local)]',
    @owner_login_name = N'sa',
    @job_id = @jobId OUTPUT;

PRINT '✅ Job creado con ID: ' + CAST(@jobId AS NVARCHAR(50));
GO

-- =====================================================
-- PASO 3: Agregar Step (ejecutar el SP)
-- =====================================================
EXEC msdb.dbo.sp_add_jobstep
    @job_name = N'Odoo_DetectarProductosNuevos',
    @step_name = N'Ejecutar sp_job_diff_productos',
    @step_id = 1,
    @cmdexec_success_code = 0,
    @on_success_action = 1,  -- Quit with success
    @on_fail_action = 2,     -- Quit with failure
    @retry_attempts = 0,
    @retry_interval = 0,
    @subsystem = N'TSQL',
    @command = N'EXEC IntegracionOdoo.dbo.sp_job_diff_productos;',
    @database_name = N'IntegracionOdoo';

PRINT '✅ Step agregado correctamente';
GO

-- =====================================================
-- PASO 4: Crear Schedule (cada 1 minuto)
-- =====================================================
DECLARE @schedule_id INT;

EXEC msdb.dbo.sp_add_schedule
    @schedule_name = N'Cada1Minuto_Productos',
    @enabled = 1,
    @freq_type = 4,              -- Daily
    @freq_interval = 1,          -- Every 1 day
    @freq_subday_type = 4,       -- Minutes
    @freq_subday_interval = 1,   -- Every 1 minute
    @active_start_time = 0,      -- 00:00:00
    @active_end_time = 235959,   -- 23:59:59
    @schedule_id = @schedule_id OUTPUT;

PRINT '✅ Schedule creado con ID: ' + CAST(@schedule_id AS NVARCHAR(10));
GO

-- =====================================================
-- PASO 5: Asociar Schedule al Job
-- =====================================================
EXEC msdb.dbo.sp_attach_schedule
    @job_name = N'Odoo_DetectarProductosNuevos',
    @schedule_name = N'Cada1Minuto_Productos';

PRINT '✅ Schedule asociado al Job';
GO

-- =====================================================
-- PASO 6: Agregar Job al Server
-- =====================================================
EXEC msdb.dbo.sp_add_jobserver
    @job_name = N'Odoo_DetectarProductosNuevos',
    @server_name = N'(local)';

PRINT '✅ Job agregado al servidor local';
GO

-- =====================================================
-- PASO 7: Verificar Job creado
-- =====================================================
SELECT 
    j.job_id,
    j.name AS job_name,
    j.enabled,
    j.description,
    s.name AS schedule_name,
    CASE s.freq_type
        WHEN 4 THEN 'Daily'
        WHEN 8 THEN 'Weekly'
        ELSE 'Other'
    END AS frequency_type,
    CASE s.freq_subday_type
        WHEN 4 THEN 'Every ' + CAST(s.freq_subday_interval AS VARCHAR(5)) + ' minute(s)'
        WHEN 8 THEN 'Every ' + CAST(s.freq_subday_interval AS VARCHAR(5)) + ' hour(s)'
        ELSE 'Other'
    END AS sub_frequency,
    j.date_created,
    j.date_modified
FROM msdb.dbo.sysjobs j
LEFT JOIN msdb.dbo.sysjobschedules js ON j.job_id = js.job_id
LEFT JOIN msdb.dbo.sysschedules s ON js.schedule_id = s.schedule_id
WHERE j.name = N'Odoo_DetectarProductosNuevos';
GO

PRINT '';
PRINT '========================================';
PRINT '✅ JOB CREADO Y CONFIGURADO EXITOSAMENTE';
PRINT '========================================';
PRINT '';
PRINT '📋 Detalles:';
PRINT '   Nombre: Odoo_DetectarProductosNuevos';
PRINT '   Frecuencia: Cada 1 minuto';
PRINT '   Estado: Habilitado';
PRINT '   Comando: EXEC IntegracionOdoo.dbo.sp_job_diff_productos';
PRINT '';
PRINT '🧪 Para ejecutar manualmente:';
PRINT '   EXEC msdb.dbo.sp_start_job @job_name = ''Odoo_DetectarProductosNuevos'';';
PRINT '';
PRINT '🔍 Para ver historial de ejecuciones:';
PRINT '   SELECT TOP 20 * FROM msdb.dbo.sysjobhistory';
PRINT '   WHERE job_id = (SELECT job_id FROM msdb.dbo.sysjobs WHERE name = ''Odoo_DetectarProductosNuevos'')';
PRINT '   ORDER BY run_date DESC, run_time DESC;';
PRINT '';
PRINT '⏸️  Para deshabilitar:';
PRINT '   EXEC msdb.dbo.sp_update_job @job_name = ''Odoo_DetectarProductosNuevos'', @enabled = 0;';
PRINT '';
PRINT '▶️  Para habilitar:';
PRINT '   EXEC msdb.dbo.sp_update_job @job_name = ''Odoo_DetectarProductosNuevos'', @enabled = 1;';
PRINT '';
GO

-- =====================================================
-- OPCIONAL: Ejecutar job inmediatamente para probar
-- =====================================================
-- Descomenta las siguientes líneas si quieres probarlo ahora:

-- PRINT '🧪 Ejecutando job por primera vez...';
-- EXEC msdb.dbo.sp_start_job @job_name = N'Odoo_DetectarProductosNuevos';
-- WAITFOR DELAY '00:00:05'; -- Esperar 5 segundos
-- 
-- -- Ver resultado
-- SELECT TOP 5
--     j.name AS job_name,
--     h.step_name,
--     CASE h.run_status
--         WHEN 0 THEN 'Failed'
--         WHEN 1 THEN 'Succeeded'
--         WHEN 2 THEN 'Retry'
--         WHEN 3 THEN 'Canceled'
--     END AS status,
--     h.run_date,
--     h.run_time,
--     h.run_duration,
--     h.message
-- FROM msdb.dbo.sysjobhistory h
-- INNER JOIN msdb.dbo.sysjobs j ON h.job_id = j.job_id
-- WHERE j.name = 'Odoo_DetectarProductosNuevos'
-- ORDER BY h.run_date DESC, h.run_time DESC;

GO
