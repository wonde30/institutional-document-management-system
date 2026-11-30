# WU-DMS Migration Guide (Windows → Ubuntu 24.04)

This package contains a clean, minimal, reproducible copy of the Wollo University
Document Management System plus **one** verified export of the actual working
database. The original Windows working directory and its database were **not**
modified.

## 1. Package contents

```
WU-DMS-MIGRATION/
├── application/            Clean application source (no vendor, no node_modules)
│   ├── server/             Laravel 13 backend
│   ├── client/             Vue 3 + Vite + TS frontend
│   ├── docker/ .github/ docs/ tools/
│   ├── docker-compose.yml  README.md .editorconfig .gitignore
├── database/
│   └── wu_dms_test.sql     Single portable export (schema + real data + demo user)
├── MIGRATION-GUIDE.md      This file
├── DEMO-ACCESS.md          Demo account instructions
└── CLEANUP-REPORT.md       What was excluded, sizes, DB verification, limitations
```

`vendor/` and `node_modules/` are intentionally **absent** and must be installed
on Ubuntu from `composer.lock` / `package-lock.json`.

## 2. Target stack (Ubuntu 24.04)

| Component | Version |
|-----------|---------|
| PHP | 8.4+ with extensions: `openssl pdo_mysql mbstring dom xml xmlwriter ctype tokenizer fileinfo curl gd zip intl` |
| Composer | 2.x |
| MySQL | 8.4 |
| Node.js / npm | 20+ / 10+ |
| Vue | 3 · TypeScript · Vite · Tailwind CSS 4 |

No new frameworks or dependencies are introduced.

## 3. Install steps

### 3.1 System packages

```bash
sudo apt update
sudo apt install -y php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-gd php8.4-zip php8.4-intl php8.4-bcmath unzip
# MySQL 8.4 (use the vendor repo if not in the default archive)
sudo apt install -y mysql-server
# Node.js 20+ (NodeSource) and npm
curl -fsSL https://deb.nodesource.com/setup_20.x | sudo -E bash -
sudo apt install -y nodejs
```

### 3.2 Backend

```bash
cd application/server
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit `.env` and set at least:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-host
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=wu_dms_test
DB_USERNAME=wu_dms_user
DB_PASSWORD=<strong-password>
SANCTUM_STATEFUL_DOMAINS=your-host
FRONTEND_URL=https://your-host
SESSION_DOMAIN=your-host
```

> `.env.example` ships with `CACHE_STORE=database` (corrected from the invalid
> `log` value — see CLEANUP-REPORT). The `cache`, `sessions`, `jobs` tables are
> present in the export, so the database drivers work out of the box.

### 3.3 Database restore

The export creates the `wu_dms_test` database itself:

```bash
sudo mysql -u root -p < database/wu_dms_test.sql
```

Grant the app user access:

```sql
CREATE USER 'wu_dms_user'@'127.0.0.1' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON wu_dms_test.* TO 'wu_dms_user'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Then confirm:

```bash
cd application/server
php artisan migrate:status      # 132 Ran, 1 Pending (pre-existing, see report)
```

> One migration (`2026_11_27_020002_add_idempotency_key_to_notification_events_table`)
> is **Pending in the original database**. It is reproduced faithfully. Do **not**
> run `migrate` until the owner decides; running it changes schema.

### 3.4 Storage & permissions

```bash
cd application/server
sudo mkdir -p storage/app/{private,documents,backups,pki,pki_backups,temp,output_letters}
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

The empty `storage/app/*` skeletons are included (with `.gitignore`). Uploaded
documents, PKI keys and backups are **not** included (see CLEANUP-REPORT §5/§10).

### 3.5 Frontend

```bash
cd application/client
npm ci
npm run build        # outputs to client/dist
```

Serve `client/dist` via Nginx/Apache, or use `npm run dev` for local development.
Point the SPA at the backend through the configured `FRONTEND_URL` /
`SANCTUM_STATEFUL_DOMAINS` / `CORS_ALLOWED_ORIGINS`.

### 3.6 Queue (optional)

`QUEUE_CONNECTION=database`. For background jobs run a worker:

```bash
php artisan queue:work
```

## 4. Post-install smoke test

```bash
curl http://127.0.0.1:8000/api/v1/health        # {"status":"healthy",...}
```

Log in with the demo account (see DEMO-ACCESS.md).

## 5. Notes / non-blocking items

- `DatabaseBackupService` and `OcrTextExtractionService` contain Windows default
  binary paths but fall back to `/usr/bin`, `/usr/local/bin` and `which`/`where`,
  so they work on Ubuntu when `mysqldump`/`mysql`/`tesseract` are on PATH. OCR is
  optional.
- No machine-specific absolute paths are stored in config or `installed-fonts.json`
  (font keys are relative).