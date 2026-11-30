# WU-DMS Demo Access

A dedicated, clearly-identified demo account was added **only to the migration
database copy** (`database/wu_dms_test.sql`). The original working database was
not modified.

## Demo credentials

| Field | Value |
|-------|-------|
| Email | `demo@migration.test` |
| Password | `WdmDemo!2026Migration` |
| Role | `staff` (Staff Member) — **not** super-admin |
| Scope | global |
| Organization | Wollo University (WU) |
| Status | active |

The account uses the application's existing `User`, `Role`, `AuthorizationScope`,
`OrganizationMembership`, `PrimaryMembership` and `StaffProfile` models/tables —
no business logic was changed.

## How to use

1. Start backend (`php artisan serve`) and serve the built frontend.
2. Open the SPA and log in with the credentials above.
3. The demo user has 14 effective permissions (e.g. `documents.view`) and can
   browse documents and the dashboard. It does **not** have administrative or
   super-admin privileges.

## Security notes

- This password is documented here only. It is **not** written into application
  code and is **not** committed to Git (this file lives in the migration package,
  outside the source tree).
- Change or disable the demo account before any production deployment:
  ```sql
  UPDATE users SET status='inactive' WHERE email='demo@migration.test';
  -- or set a new password via: php artisan tinker -> Hash::make(...)
  ```

## Existing institutional accounts (unchanged)

The export also preserves the 11 real accounts already in the database
(`admin@wu.edu.et`, `sysadmin@wu.edu.et`, `dean.technology@wu.edu.et`, …). Their
passwords are stored as bcrypt hashes and were **not** changed, so they cannot be
documented here. The legacy `UserSeeder` is schema-incompatible with the current
`users` table and was not used. If you need access to one of these accounts, reset
its password on the migrated system (not in this package).