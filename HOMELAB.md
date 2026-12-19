# Mikel Media Billing (Invoice Ninja v5) — Guía Local y Homelab

Tu repositorio personalizado de **Invoice Ninja v5.14.1** con:
- Stack Docker Compose (`PHP 8.4`, `Nginx`, `MariaDB 11.4`, `Redis 7`, `Gotenberg v8`, `Queue Worker`, `Scheduler`, `Cloudflare Tunnel`)
- Tema **Mikel Media Cyberpunk** (Portal Cliente, Login, Setup, Correos oscuros, PDF de Factura)
- **Mikel Media Billing Control Center (`/mikel`)**:
  - Motor de Propuestas IA conectado a **TwentyCRM** (`POST /api/v1/mikel/proposals/from-notes`)
  - Flujo de Aprobaciones (`Draft → Pending Approval → Approved`)
  - Planes de Pago en cuotas (`50/50`, `30/40/30`, `3x`, `6x`)
  - Split Billing por porcentaje o monto fijo
  - Alertas *Evergreen Retainer* + **Servidor MCP nativo** (`/api/v1/mcp`)

---

## 1. Correr en Local (Tu Mac)

```bash
cd ~/dev/invoiceninja
docker compose up -d
```

- **Admin Invoice Ninja:** `http://localhost:8080`
- **Panel Mikel Media (`/mikel`):** `http://localhost:8080/mikel`
- **Mailpit (correos locales):** `http://localhost:8025`
- **Sembrar/actualizar catálogo Mikel Media:**
  ```bash
  docker compose exec app php artisan mikel:seed-services
  ```
- **Correr pruebas automatizadas:**
  ```bash
  docker compose exec app ./vendor/bin/phpunit tests/Feature/MikelMedia/MikelMediaBillingTest.php
  ```

---

## 2. Desplegar en tu Homelab (+ Cloudflare Tunnel)

En tu servidor Linux del Homelab (con Docker y Docker Compose instalados):

1. **Clona tu rama de GitHub:**
   ```bash
   git clone -b mikel-media https://github.com/MikelMedia/invoiceninja.git
   cd invoiceninja
   ```
2. **Crea tu `.env` de producción:**
   ```bash
   cp .env.homelab.example .env
   ```
   Edita `.env` y llena:
   - `APP_KEY` nuevo: `echo "base64:$(openssl rand -base64 32)"`
   - `APP_URL=https://facturas.tudominio.com`
   - Contraseñas seguras en `DB_PASSWORD` y `DB_ROOT_PASSWORD`
   - Tu token de Cloudflare Tunnel en `CLOUDFLARE_TUNNEL_TOKEN` (apuntando el Public Hostname en Cloudflare Zero Trust a `http://nginx:80`)
   - Opcional cuando estés listo: `MIKEL_AI_PROVIDER=omniroute`, `MIKEL_AI_BASE_URL` (ej. `http://<ip-homelab>:20128/v1`), `MIKEL_AI_MODEL`, `MIKEL_AI_API_KEY`, `MIKEL_WEBHOOK_SECRET` y credenciales SMTP reales.
3. **Levanta el stack en modo producción:**
   ```bash
   docker compose -f docker-compose.yml -f docker-compose.homelab.yml --profile tunnel up -d --build
   ```
   *(Sin Cloudflare Tunnel, quita `--profile tunnel` y pon `BIND_ADDR=0.0.0.0` en `.env` para acceso por LAN).*
4. **Inicializa en tu dominio** (`/setup`), entra al panel y siembra tus servicios:
   ```bash
   docker compose exec app php artisan mikel:seed-services
   ```
