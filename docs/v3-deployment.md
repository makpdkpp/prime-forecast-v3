# Deploy V3 from main

## Before switching traffic

- Back up the current database, deployed release, `.env`, `storage/`, and
  `public/uploads/`. Verify that the backup can be restored.
- Keep the existing `APP_KEY`. Do not run `key:generate` during an upgrade.
- Use a supported, patched PHP runtime with the extensions required by
  `composer check-platform-reqs --no-dev`, including ZIP for Excel features.
  Verify both the web handler and the CLI used for deployment.
- Use `public/` as the web document root. Preserve writable storage and uploads;
  create the `public/storage` link if this is a new release directory.
- Set `APP_ENV=production`, `APP_DEBUG=false`, and the correct HTTPS `APP_URL`.
  Preserve database, SMTP, session and storage settings from the current deployment.
- Keep MCP disabled unless its separate server and OAuth configuration have been
  deployed and verified. MCP Create remains restricted to staging/testing.
- If there is a legacy `PRIME_MCP_SALES_CREATE_USER_IDS` list, leave it configured
  until migration completes. The migration imports those grants once; subsequent
  changes use `/admin/users`.

## Deployment sequence

Use a staging copy of the actual production database to rehearse this sequence.
Do not allow V2 and V3 to accept writes simultaneously during the switch.

1. Stop writes/enable maintenance, then take the final database backup.
2. Check out the reviewed `main` release and record its commit SHA.
3. Run `composer install --no-dev --prefer-dist --optimize-autoloader`.
   Install from `composer.lock`; do not run `composer update` on the server.
4. Build assets with `npm ci` and `npm run build`, or deploy the build produced
   from this same commit. The build machine needs the Node version required by
   the locked Vite dependencies; Node is not needed for PHP request handling.
5. After applying the release's `.env`, run `php artisan config:clear` and
   `php artisan migrate:status`. Confirm the database target and pending migrations.
6. Run `php artisan migrate --force`. Do not use `migrate:fresh`, `refresh`, or
   production seeders. Recheck `php artisan migrate:status`.
7. Rebuild config/view caches, restart PHP workers and any queue workers, and
   smoke-test before reopening traffic. Ensure maintenance is disabled afterward.

Relative to the local V2 database inspected on 2026-11-30, all 25 V2 migrations
had run. The four additional V3 migrations are:

| Migration | Change |
| --- | --- |
| `2026_08_24_000001_create_mcp_audit_logs_table` | MCP audit table |
| `2026_08_25_000001_create_mcp_oauth_tables` | OAuth client, code and refresh-token tables |
| `2026_10_02_000001_create_mcp_sales_drafts_table` | Encrypted sales drafts |
| `2026_11_09_000001_add_mcp_sales_create_enabled_to_user` | Create permission flag, default off, with one-time legacy grant import |

This is a local observation, not proof of production migration state. If older
migrations are pending on the server, review them before proceeding: they include
forecast-target migration, fiscal-year conversion and legacy column removal.
Historical migrations already recorded as run must not be rerun to apply file edits.

## Acceptance and rollback

Verify login/2FA, Sales/Team Admin/Admin scope, create/edit/transfer of projects,
forecast and target totals, quarter filters, avatar files, Excel and PDF exports.
The updated timeline validation may reject inconsistent dates in old projects.
For MCP, verify the separate Node service, OAuth and read scope on staging;
Create also needs the user flag, explicit token ability and browser confirmation.

If acceptance fails, stop writes and switch back to the saved release/configuration.
Assess database compatibility before restoring a backup: restoration would discard
writes made after that backup. Do not use a blanket `migrate:rollback`; the baseline
and older migrations can remove business tables or data. Retain audit records.

## Local release verification (2026-11-30)

- PHP 8.3.30 CLI with ZIP enabled for verification; production PHP was not tested.
- Full PHPUnit suite: 87 tests, 554 assertions, passed against isolated SQLite and
  the seeded MySQL database `prime_forecast_v3_test`.
- `npm run build`: passed with Node 26.7.0.
- `composer audit --locked --no-dev`: no advisories after the dependency patches.
- No migration was run against the business database `prime_sale` during this review.

Actual host runtime, SMTP, reverse proxy and production smoke checks remain deployment
steps. Historical audit reports under `docs/php2shell-review-2026-10-29/` describe
their original snapshot and do not replace this release's verification.
