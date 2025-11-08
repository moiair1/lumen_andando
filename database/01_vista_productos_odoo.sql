-- =====================================================
-- Vista: vw_productos_odoo
-- Descripción: Productos sincronizables a Odoo 19
-- Autor: Sistema de Integración
-- Fecha: 2025-10-30
-- =====================================================

USE IntegracionOdoo;
GO

-- Eliminar vista si existe
IF OBJECT_ID('ext.vw_productos_odoo', 'V') IS NOT NULL
    DROP VIEW ext.vw_productos_odoo;
GO

-- Crear vista de productos
CREATE VIEW ext.vw_productos_odoo AS
SELECT 
    I.codigo AS sku,
    I.nombre,
    I.codigoBarras AS codigo_barra,
    I.descripcion,
    
    -- Precio con IVA de lista INVBVE (precio único para todas las sucursales)
    -- Subconsulta para obtener el precio final calculado
    (
        SELECT TOP 1 
            ROUND(
                CAST(
                    CAST(PI.precio AS NUMERIC(10,2)) + 
                    CAST(PI.precio AS NUMERIC(10,2)) * 
                    CONVERT(INT, ROUND(T.porcentaje, 0)) / 100 
                    AS NUMERIC(10,0)
                ), -2
            )
        FROM Gestion.dbo.invPrecioItem PI
        INNER JOIN Gestion.dbo.invTipoListaPrecio LP ON LP.id = PI.idTipoListaPrecio
        LEFT JOIN Gestion.dbo.admTasa T ON T.id = I.idTasa
        WHERE PI.idItem = I.id 
          AND LP.referencia = 'INVBVE'
          AND PI.precio IS NOT NULL
    ) AS list_price,
    
    -- Campos adicionales
    I.id AS idItem,
    I.fechaModificacion,
    I.estado,
    PR.numero AS numeroProveedor,
    I.actualizaStock
    
FROM Gestion.dbo.invItem I
INNER JOIN Gestion.dbo.baseRol PR ON I.idProveedorDefecto = PR.id

WHERE 
    I.estado = 1                    -- Solo productos activos
    AND PR.numero = '9999'          -- Solo proveedor específico
    AND I.actualizaStock = 1        -- Solo productos con control de stock
    AND I.codigo IS NOT NULL        -- SKU obligatorio
    AND LEN(I.codigo) > 0;          -- SKU no vacío

GO

-- Verificar vista creada
SELECT COUNT(*) AS total_productos
FROM ext.vw_productos_odoo;
GO

-- Ejemplo de consulta
SELECT TOP 5 
    sku,
    nombre,
    codigo_barra,
    list_price,
    fechaModificacion
FROM ext.vw_productos_odoo
ORDER BY fechaModificacion DESC;
GO

PRINT '✅ Vista ext.vw_productos_odoo creada correctamente';
GO
