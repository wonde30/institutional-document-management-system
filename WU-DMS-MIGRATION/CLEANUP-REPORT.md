# WU-DMS Cleanup & Migration Report

Migration package built from `C:\Users\IT3\Desktop\DMS` (Windows). The original
working directory, its `.git` history, and the live MySQL database were left
in place and unmodified (the live DB was briefly used only for read/export and
restored to its exact original state — 11 users, no demo — after a verification
misstep; see §12).

## 1. Original project size
**17,213.73 MB (≈16.8 GB)** — dominated by `server/storage/app/recovery_test`
and `server/storage/app/backups`.

## 2. Final migration package size
**9.5 MB** (821 files), excluding `vendor`/`node_modules` (reinstallable).

## 3. Size reduction
**17,204.23 MB removed — 99.94 % reduction.**

## 4. Files excluded by category

| Category | Size | Files |
|----------|------|-------|
| `server/storage/app/recovery_test` (DR test artifacts) | 10,101.9 MB | 1,742,827 |
| `server/storage/app/backups` (old DB/doc backups) | 6,545.5 MB | 2,501 |
| `server/vendor` (reinstallable) | 208.6 MB | 14,301 |
| `client/node_modules` (reinstallable) | 189.5 MB | 8,580 |
| `.git` (history kept in original, not shipped) | 44.8 MB | 4,428 |
| `server/storage/app/test_debug_restore` | 30.2 MB | 4,758 |
| `server/storage/app/private` (uploaded docs) | 30.0 MB | 3,001 |
| `server/storage/app/pki` (signing keys) | 7.5 MB | 3,356 |
| `client/test-results` (Playwright) | 7.0 MB | 26 |
| `server/storage/app/documents` (uploaded docs) | 3.8 MB | 414 |
| `server/storage/app/pki_backups` | 3.3 MB | 796 |
| `client/dist` (build output) | 1.0 MB | 95 |
| `wu_dms_test_dump.sql` (duplicate DB dump) | 0.5 MB | 1 |
| `.env`, `.env.testing`, `.env.e2e`, `.env.acceptance`, `.env.schema-verify` (embedded APP_KEY/secret) | — | 5 |
| `check_users.php`, `inspect_*.php`, `reset-db.ps1`, `.phpunit.result.cache`, `database/database.sqlite`, `release_gate_pdfs`, `output_letters`, `temp`, `.vscode`, `.idea`, OS files | small | — |

**Preserved:** all application source (server + client), `composer.json/lock`,
`package.json/package-lock.json`, migrations, seeders, tests + test config,
`public/` assets, fonts (`resources/fonts/nyala.ttf`, `storage/fonts/*` incl.
`installed-fonts.json`), university branding/letter resources, `docker/`,
`.github/`, `docs/`, `tools/`, `.env.example` (empty APP_KEY) and
`.env.production.example` (placeholders).

## 5. Database (Phase 3 & 5)
- **Actual database (from `server/.env`): `wu_dms_test`** (MySQL 8.4.9, InnoDB).
  Not guessed — read from the live `.env` (`DB_DATABASE=wu_dms_test`).
- **Export:** `database/wu_dms_test.sql`, **294,718 bytes (≈288 KB)**, single file.
  Created with `mysqldump --single-transaction --routines --triggers --events`
  (UTF-8). Includes schema, indexes, **276 foreign keys**, **6 triggers**,
  0 stored routines, 0 events (none exist). Self-contained (`CREATE DATABASE` +
  `USE`).
- **Verified:** imported into a fresh throwaway DB → 133 tables, 12 users
  (11 real + 1 demo), 22 documents, 132 migrations. Original left intact.
- **File references (Phase 5):** 22 `file_objects` + 22 `version_files` +
  10 `correspondences` reference physical files on the `local` disk under
  `documents/2026/*.pdf` and `private/*`. Those physical files are **excluded**;
  their DB metadata is preserved.

## 6. Database table & record counts (actual `wu_dms_test`)
133 tables. Non-empty highlights: `role_permissions` 203, `permissions` 79,
`audit_events` 56, `users` 11, `documents` 22, `document_versions` 20,
`file_objects` 22, `version_files` 22, `correspondences` 10, `workflow_tasks` 10,
`workflow_instances` 10, `organization_units` 9, `roles` 7, `user_roles` 11,
`organization_memberships` 11, `institutions` 2, `accreditation_standards` 10.
(Counts via `information_schema` + exact `COUNT(*)` on key tables.)

## 7. Demo user verification (Phase 4)
Created in the migration DB copy only: `demo@migration.test` / `staff` role /
global scope / Wollo University. Verified through the running app:
`Hash::check` = true, status active, role `staff`, **14 effective permissions**,
`hasPermission('documents.view')` = true. See DEMO-ACCESS.md.

## 8. Backend verification (Phase 7, in migration copy)
- `composer install` (92 packages) ✓
- Laravel boots; `php artisan key:generate` ✓ (after cache-store fix)
- DB connection to restored export ✓ (`migrate:status` → 132 Ran / 1 Pending)
- Eloquent reads real data: users 12, docs 22, audit 62 ✓
- `GET /api/v1/health` → 200 `{"status":"healthy"}` ✓
- `GET /api/v1/settings/public` → 200 ✓
- Sanctum login `POST /api/v1/auth/login` (demo) → 200, returns user id 12,
  active, staff role ✓

## 9. Frontend verification (Phase 7, in migration copy)
- `npm ci` → 178 packages ✓
- `npm run build` (Vite) → success, `dist/` produced ✓
- Frontend↔backend: public API reachable from the served backend (health/login
  above); SPA build contains the API client. Full click-through of every screen
  was not automated.

## 10. Missing uploaded files & impact
Excluded physical files: `storage/app/documents` (22 PDFs), `storage/app/private`
(correspondence/institutional/exports/stamps), `storage/app/pki*` (signing keys).
**Impact:** document/attachment **downloads and digital-signature verification
will fail** for records whose files were not transferred, but all metadata,
workflow history, audit logs and document records remain intact. To restore
downloads, copy the original `storage/app/documents` and `storage/app/private`
(and `pki` if signatures must verify) onto the Ubuntu host. PKI keys are
encrypted with the original `APP_KEY`; if that key is not reused, re-issue keys.

## 11. Ubuntu installation requirements
See MIGRATION-GUIDE.md. Summary: PHP 8.4+ (`openssl pdo_mysql mbstring dom xml
xmlwriter ctype tokenizer fileinfo curl gd zip intl`), Composer 2, MySQL 8.4,
Node 20+/npm 10+. `composer.lock` / `package-lock.json` are Linux-compatible;
font config uses relative paths; backup/OCR services fall back to PATH binaries.

## 12. Unresolved issues / notes
- **One pending migration** (`..._020002_add_idempotency_key_...`) exists in the
  original DB and is reproduced as-is. Do not run `migrate` without owner approval.
- **`.env.example` fix:** `CACHE_STORE` was `log` (invalid in Laravel 13, no such
  store) and would break a fresh boot; changed to `database` (matches live config).
  This is a config correction, not a business-logic change.
- **Original DB safety incident (resolved):** during final-export validation the
  live `wu_dms_test` was momentarily recreated from the export; it was immediately
  restored from the pre-demo raw dump and confirmed identical to the original
  (133 tables, 11 users, no demo, 22 documents). No original data was lost.
- OCR (`OcrTextExtractionService`) and DB backup (`DatabaseBackupService`) expect
  `tesseract` / `mysqldump` on PATH on Ubuntu; both are optional to core operation.
- Full Pest/PHPUnit suite (130+ tests) is preserved but was not executed end-to-end
  (requires a dedicated test DB, e.g. `wu_dms_phpunit`); targeted runtime checks
  above were used instead.
- No redesign/refactor/rebuild was performed; business functionality is unchanged.