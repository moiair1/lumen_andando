# 📥 GUÍA DE INSTALACIÓN COMPLETA

## 🎯 PASO A PASO

### 1️⃣ EXTRACCIÓN DEL PROYECTO

**En Linux:**
```bash
cd /var/www
tar -xzf integracion-odoo19-completo.tar.gz
cd proyecto-completo
```

**En Windows:**
```
1. Extraer integracion-odoo19-completo.tar.gz con 7-Zip o WinRAR
2. Copiar carpeta "proyecto-completo" a C:\inetpub\wwwroot\
3. Renombrar a "integracion-odoo19" (opcional)
```

---

### 2️⃣ INSTALAR DEPENDENCIAS

```bash
composer install
```

**Si no tienes Composer:**
```bash
# Linux
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

# Windows
# Descargar de: https://getcomposer.org/Composer-Setup.exe
```

---

### 3️⃣ CONFIGURAR .ENV

```bash
cp .env.example .env
nano .env
```

**Configurar estos valores obligatorios:**

```env
# SQL Server
DB_HOST=EQUIPO-SERVICE
DB_PORT=1436
DB_USERNAME=sa
DB_PASSWORD=TU_PASSWORD_AQUI

# Odoo 19
ODOO_URL=http://192.168.193.97:8069
ODOO_DB=erpcentral
ODOO_UID=2
ODOO_API_KEY=TU_API_KEY_AQUI
```

**Obtener API Key de Odoo:**
1. Login en Odoo → Usuario (esquina superior derecha)
2. Mi Perfil → Preferencias
3. Seguridad → Clave API
4. Generar nueva clave → Copiar

---

### 4️⃣ EJECUTAR SCRIPTS SQL

**Opción A: Desde SSMS (Recomendado)**

1. Abrir SQL Server Management Studio
2. Conectar a: `EQUIPO-SERVICE,1436`
3. Ejecutar en orden:

```sql
-- Base: IntegracionOdoo
:r C:\ruta\proyecto-completo\database\01_vista_productos_odoo.sql
GO

:r C:\ruta\proyecto-completo\database\02_sp_job_diff_productos.sql
GO

-- Cambiar a base: msdb
USE msdb;
GO
:r C:\ruta\proyecto-completo\database\03_job_sql_agent_productos.sql
GO
```

**Opción B: Desde línea de comandos**

```bash
cd database

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d IntegracionOdoo -i 01_vista_productos_odoo.sql

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d IntegracionOdoo -i 02_sp_job_diff_productos.sql

sqlcmd -S EQUIPO-SERVICE,1436 -U sa -P TU_PASSWORD -d msdb -i 03_job_sql_agent_productos.sql
```

---

### 5️⃣ VERIFICAR INSTALACIÓN SQL

```sql
-- 1. Verificar vista
USE IntegracionOdoo;
SELECT COUNT(*) AS total FROM ext.vw_productos_odoo;
-- Debe devolver > 0

-- 2. Verificar SP
EXEC dbo.sp_job_diff_productos;
-- Debe ejecutar sin errores

-- 3. Verificar cola
SELECT TOP 5 * FROM outbox_product WHERE processed_at IS NULL;
-- Debe mostrar productos

-- 4. Verificar job
USE msdb;
SELECT name, enabled FROM sysjobs WHERE name = 'Odoo_DetectarProductosNuevos';
-- Debe mostrar enabled = 1
```

---

### 6️⃣ DAR PERMISOS (Linux)

```bash
chmod -R 775 storage/
chmod -R 775 bootstrap/cache/
chmod +x scripts/*.sh
chmod +x artisan

# Si usas www-data
chown -R www-data:www-data storage/
chown -R www-data:www-data bootstrap/cache/
```

---

### 7️⃣ INICIAR API

**Opción A: PHP Built-in Server (Desarrollo)**

```bash
php -S localhost:7000 -t public/
```

**Opción B: Nginx (Producción)**

Crear `/etc/nginx/sites-available/integracion-odoo`:

```nginx
server {
    listen 7000;
    server_name localhost;
    root /var/www/proyecto-completo/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.1-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/integracion-odoo /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl restart nginx
```

**Opción C: Apache (Windows/Linux)**

Crear VirtualHost en `httpd.conf` o `httpd-vhosts.conf`:

```apache
<VirtualHost *:7000>
    DocumentRoot "C:/inetpub/wwwroot/proyecto-completo/public"
    <Directory "C:/inetpub/wwwroot/proyecto-completo/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>

Listen 7000
```

---

### 8️⃣ PROBAR API

```bash
# 1. Health check
curl http://localhost:7000/api/health

# 2. Test Odoo
curl http://localhost:7000/api/odoo/test

# 3. Ver productos pendientes
curl http://localhost:7000/api/pending/products

# 4. Simulación (DRY RUN)
curl -X POST http://localhost:7000/api/product/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 5, "dry_run": true}'

# 5. Sincronización REAL
curl -X POST http://localhost:7000/api/product/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 10, "dry_run": false}'
```

---

### 9️⃣ VERIFICAR EN ODOO

1. Login en Odoo: http://192.168.193.97:8069
2. Ir a: **Inventario → Productos**
3. Buscar producto por SKU
4. Verificar:
   - ✅ Producto existe
   - ✅ Precio correcto
   - ✅ Tab "Inventario" → "Rastrear inventario" marcado

---

### 🔟 INSTALAR CRON (Opcional)

**Linux:**
```bash
sudo ./scripts/install_cron.sh
```

**Windows Task Scheduler:**
```powershell
# Crear tarea programada que ejecute cada 30 segundos
schtasks /create /tn "Odoo Sync Productos" /tr "C:\php\php.exe C:\inetpub\wwwroot\proyecto-completo\scripts\sync_productos.php" /sc minute /mo 1
```

---

## ✅ CHECKLIST FINAL

- [ ] Proyecto extraído
- [ ] Composer install ejecutado
- [ ] .env configurado
- [ ] Scripts SQL ejecutados
- [ ] Vista devuelve productos
- [ ] SP funciona correctamente
- [ ] Job SQL Server habilitado
- [ ] Permisos configurados
- [ ] API responde en /api/health
- [ ] Odoo test OK (/api/odoo/test)
- [ ] Productos se sincronizan
- [ ] Productos aparecen en Odoo
- [ ] CRON instalado (opcional)

---

## 🚨 TROUBLESHOOTING

### Error: "Class OdooClient not found"

```bash
composer dump-autoload
```

### Error: "Could not open input file: artisan"

```bash
chmod +x artisan
```

### Error: "Permission denied" en storage/

```bash
chmod -R 775 storage/ bootstrap/cache/
chown -R www-data:www-data storage/ bootstrap/cache/
```

### Error: "SQL Server connection failed"

Verificar:
1. Servidor SQL Server está corriendo
2. Puerto 1436 está abierto
3. Credenciales en .env son correctas
4. Firewall permite conexión

### Error: "Odoo connection failed"

Verificar:
1. Odoo está corriendo: http://192.168.193.97:8069
2. API Key es correcta
3. UID es correcto (normalmente 2)
4. Base de datos existe

---

## 📞 SOPORTE

Ver documentación adicional:
- `README.md` - Documentación principal
- `INICIO_RAPIDO.md` - Guía de 5 minutos
- `docs/ODOO19.md` - Específico Odoo 19
- `database/README.md` - Scripts SQL

---

**¿Listo?** ¡Comienza con el PASO 1! 🚀
