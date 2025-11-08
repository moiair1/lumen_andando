-- =====================================================
-- Stored Procedure: sp_job_diff_productos
-- Descripción: Detecta productos nuevos o modificados
--              y los inserta en outbox_product
-- Autor: Sistema de Integración
-- Fecha: 2025-10-30
-- Frecuencia: Cada 1 minuto (SQL Server Agent)
-- =====================================================

USE IntegracionOdoo;
GO

-- Eliminar SP si existe
IF OBJECT_ID('dbo.sp_job_diff_productos', 'P') IS NOT NULL
    DROP PROCEDURE dbo.sp_job_diff_productos;
GO

CREATE PROCEDURE dbo.sp_job_diff_productos
AS
BEGIN
    SET NOCOUNT ON;
    
    DECLARE @inicio DATETIME2 = SYSUTCDATETIME();
    DECLARE @productos_nuevos INT = 0;
    DECLARE @productos_modificados INT = 0;
    DECLARE @error_msg NVARCHAR(MAX) = NULL;
    
    BEGIN TRY
        
        -- =====================================================
        -- PASO 1: Detectar productos NUEVOS
        -- =====================================================
        INSERT INTO dbo.outbox_product 
        (
            sku, 
            nombre, 
            codigo_barra, 
            list_price, 
            created_at, 
            processed_at, 
            error_msg,
            action
        )
        SELECT 
            P.sku,
            P.nombre,
            P.codigo_barra,
            P.list_price,
            SYSUTCDATETIME() AS created_at,
            NULL AS processed_at,
            NULL AS error_msg,
            'upsert' AS action
        FROM ext.vw_productos_odoo P
        WHERE NOT EXISTS (
            -- No existe en outbox con el mismo SKU
            SELECT 1 
            FROM dbo.outbox_product O 
            WHERE O.sku = P.sku
        );
        
        SET @productos_nuevos = @@ROWCOUNT;
        
        -- =====================================================
        -- PASO 2: Detectar productos MODIFICADOS
        -- =====================================================
        -- Si el producto ya fue procesado pero cambió el nombre o precio,
        -- insertar nuevo registro para re-sincronizar
        INSERT INTO dbo.outbox_product 
        (
            sku, 
            nombre, 
            codigo_barra, 
            list_price, 
            created_at, 
            processed_at, 
            error_msg,
            action
        )
        SELECT 
            P.sku,
            P.nombre,
            P.codigo_barra,
            P.list_price,
            SYSUTCDATETIME() AS created_at,
            NULL AS processed_at,
            NULL AS error_msg,
            'upsert' AS action
        FROM ext.vw_productos_odoo P
        INNER JOIN (
            -- Último registro procesado de cada SKU
            SELECT 
                sku,
                MAX(id) AS ultimo_id
            FROM dbo.outbox_product
            WHERE processed_at IS NOT NULL
            GROUP BY sku
        ) ULT ON ULT.sku = P.sku
        INNER JOIN dbo.outbox_product O ON O.id = ULT.ultimo_id
        WHERE 
            -- Detectar cambios en campos importantes
            (
                O.nombre != P.nombre
                OR ISNULL(O.codigo_barra, '') != ISNULL(P.codigo_barra, '')
                OR ABS(ISNULL(O.list_price, 0) - ISNULL(P.list_price, 0)) > 0.01
            )
            -- Evitar duplicados pendientes
            AND NOT EXISTS (
                SELECT 1 
                FROM dbo.outbox_product O2 
                WHERE O2.sku = P.sku 
                  AND O2.processed_at IS NULL
            );
        
        SET @productos_modificados = @@ROWCOUNT;
        
        -- =====================================================
        -- PASO 3: Limpiar registros muy antiguos con error
        -- =====================================================
        -- Eliminar registros con error de más de 7 días
        DELETE FROM dbo.outbox_product
        WHERE error_msg IS NOT NULL
          AND created_at < DATEADD(DAY, -7, SYSUTCDATETIME());
        
        -- =====================================================
        -- PASO 4: Registrar resultado en logs
        -- =====================================================
        DECLARE @duracion_ms INT = DATEDIFF(MILLISECOND, @inicio, SYSUTCDATETIME());
        
        INSERT INTO dbo.webhook_logs 
        (
            fechaUtc,
            endpoint,
            method,
            taken,
            processed,
            errors,
            duration_ms,
            payload
        )
        VALUES (
            SYSUTCDATETIME(),
            'sp_job_diff_productos',
            'SQL_JOB',
            @productos_nuevos + @productos_modificados,
            @productos_nuevos + @productos_modificados,
            0,
            @duracion_ms,
            JSON_QUERY('{"nuevos":' + CAST(@productos_nuevos AS NVARCHAR(10)) + 
                       ',"modificados":' + CAST(@productos_modificados AS NVARCHAR(10)) + '}')
        );
        
        -- Retornar resumen
        SELECT 
            @productos_nuevos AS productos_nuevos,
            @productos_modificados AS productos_modificados,
            @productos_nuevos + @productos_modificados AS total_agregados,
            @duracion_ms AS duracion_ms;
            
    END TRY
    BEGIN CATCH
        
        -- Capturar error
        SET @error_msg = ERROR_MESSAGE();
        
        -- Registrar error en logs
        INSERT INTO dbo.webhook_logs 
        (
            fechaUtc,
            endpoint,
            method,
            taken,
            processed,
            errors,
            duration_ms,
            detalleError
        )
        VALUES (
            SYSUTCDATETIME(),
            'sp_job_diff_productos',
            'SQL_JOB',
            0,
            0,
            1,
            DATEDIFF(MILLISECOND, @inicio, SYSUTCDATETIME()),
            @error_msg
        );
        
        -- Re-lanzar error
        THROW;
        
    END CATCH;
    
END;
GO

-- =====================================================
-- PRUEBA DEL STORED PROCEDURE
-- =====================================================
PRINT '✅ Stored Procedure sp_job_diff_productos creado correctamente';
PRINT '';
PRINT '🧪 Ejecutando prueba...';
GO

EXEC dbo.sp_job_diff_productos;
GO

-- Ver productos pendientes
SELECT TOP 10
    id,
    sku,
    nombre,
    list_price,
    created_at,
    processed_at,
    error_msg
FROM dbo.outbox_product
WHERE processed_at IS NULL
ORDER BY created_at DESC;
GO
