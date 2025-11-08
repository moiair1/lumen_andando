# 🚀 Sistema de Integración Odoo 19

Sistema completo de sincronización automática entre **Gestión Líder** (SQL Server) y **Odoo 19 Community Edition**.

---

## ✨ Características

- ✅ Sincronización automática de productos
- ✅ Sincronización automática de stock multi-sucursal
- ✅ Compatible con Odoo 19 Community Edition
- ✅ API REST con Lumen 12
- ✅ Sistema robusto de logs y auditoría
- ✅ Modo dry-run para testing
- ✅ Detección automática de cambios
- ✅ Manejo de errores y reintentos

---

## 📦 Contenido del Proyecto

```
proyecto-completo/
├── app/
│   ├── Http/Controllers/
│   │   ├── OdooProductController.php  ← Sincronización de productos
│   │   └── OdooStockController.php    ← Sincronización de stock
│   ├── Services/
│   │   └── OdooClient.php             ← Cliente XML-RPC Odoo
│   ├── Console/
│   │   └── Kernel.php
│   └── Exceptions/
│       └── Handler.php
├── routes/
│   └── web.php                        ← Todos los endpoints
├── database/
│   ├── 01_vista_productos_odoo.sql
│   ├── 02_sp_job_diff_productos.sql
│   └── 03_job_sql_agent_productos.sql
├── scripts/
│   ├── cron_sync_productos.sh
│   ├── install_cron.sh
│   └── test_api_productos.sh
├── docs/
│   └── ODOO19.md
├── .env.example                       ← Configuración de ejemplo
├── composer.json
├── README.md                          ← Este archivo
├── INSTALACION.md                     ← Guía paso a paso
└── INICIO_RAPIDO.md                   ← Guía de 5 minutos
```

---

## ⚡ Instalación Rápida

### 1. Extraer proyecto

```bash
tar -xzf integracion-odoo19-completo.tar.gz
cd proyecto-completo
```

### 2. Instalar dependencias

```bash
composer install
```

### 3. Configurar

```bash
cp .env.example .env
nano .env  # Configurar credenciales
```

### 4. Ejecutar scripts SQL

Ver `INSTALACION.md` para detalles completos.

### 5. Iniciar

```bash
php -S localhost:7000 -t public/
```

### 6. Probar

```bash
curl http://localhost:7000/api/health
```

---

## 🎯 Endpoints Principales

| Método | Endpoint | Descripción |
|--------|----------|-------------|
| GET | `/` | Información general |
| GET | `/api/health` | Health check |
| GET | `/api/odoo/test` | Test conexión Odoo |
| POST | `/api/product/push-batch` | Sincronizar productos |
| POST | `/api/stock/push-batch` | Sincronizar stock |
| GET | `/api/stats` | Estadísticas |
| GET | `/api/pending/products` | Productos pendientes |
| GET | `/api/pending/stock` | Stock pendiente |

---

## 📖 Documentación

- **[INSTALACION.md](INSTALACION.md)** - Guía completa paso a paso
- **[INICIO_RAPIDO.md](INICIO_RAPIDO.md)** - Instalación en 5 minutos
- **[docs/ODOO19.md](docs/ODOO19.md)** - Específico de Odoo 19
- **[database/README.md](database/README.md)** - Scripts SQL

---

## 🔧 Requisitos

- PHP 8.1+
- Composer
- SQL Server 2019+ con SQL Server Agent
- Odoo 19 Community Edition
- Extensiones PHP:
  - `php-xmlrpc`
  - `php-curl`
  - `php-mbstring`
  - `php-sqlsrv`

---

## 📊 Arquitectura

```
SQL Server (Gestión Líder)
    ↓ (Vistas y SP)
SQL Server (IntegracionOdoo)
    ↓ (HTTP REST)
API Lumen 12
    ↓ (XML-RPC)
Odoo 19 Community
```

---

## 🎓 Uso

### Sincronizar Productos

```bash
curl -X POST http://localhost:7000/api/product/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 100, "dry_run": false}'
```

### Sincronizar Stock

```bash
curl -X POST http://localhost:7000/api/stock/push-batch \
  -H "Content-Type: application/json" \
  -d '{"limit": 100, "dry_run": false}'
```

### Ver Estadísticas

```bash
curl http://localhost:7000/api/stats
```

---

## ⚙️ Configuración

Todo se configura en `.env`:

```env
# SQL Server
DB_HOST=EQUIPO-SERVICE
DB_PORT=1436
DB_USERNAME=sa
DB_PASSWORD=tu_password

# Odoo 19
ODOO_URL=http://tu-odoo:8069
ODOO_DB=tu_base
ODOO_UID=2
ODOO_API_KEY=tu_api_key

# Sincronización
BATCH_LIMIT=100
SYNC_DRY_RUN=0
```

---

## 📈 Monitoreo

### SQL Server

```sql
-- Productos pendientes
SELECT COUNT(*) FROM IntegracionOdoo.dbo.outbox_product 
WHERE processed_at IS NULL;

-- Últimos logs
SELECT TOP 10 * FROM IntegracionOdoo.dbo.webhook_logs 
ORDER BY fechaUtc DESC;
```

### API

```bash
# Estadísticas
curl http://localhost:7000/api/stats

# Productos pendientes
curl http://localhost:7000/api/pending/products
```

---

## 🚨 Troubleshooting

Ver `INSTALACION.md` sección Troubleshooting.

---

## 📄 Licencia

Uso interno - Todos los derechos reservados

---

## 👨‍💻 Autor

Sistema de Integración - 2025

---

**¿Necesitas ayuda?** Consulta `INSTALACION.md` para guía completa.
