# Reusable Windows migration tool

Requires Windows PowerShell 5.1+ (or PowerShell 7 on Windows), Git, PHP CLI with pdo_mysql and the backend's installed Composer dependencies. The default command runs migrations only. Permission seeding requires an explicit `-Seeder` selection. The tool never bootstraps a database, runs down migrations, changes .env, issues SQL GRANT statements or changes Render settings.

## Use or update the tool

From the repository root after updating the checkout to the reviewed release, use `.\tools\Migrate-Kps.ps1` directly. It uses the same profiles as the installed copy. An old installation does not gain new switches automatically. To update an existing installation, copy both scripts together from the same reviewed checkout while the tool is idle. This preserves profile JSON and receipts.

```powershell
$kpsToolDir = Join-Path $env:LOCALAPPDATA 'KPS\MigrationTool'
New-Item -ItemType Directory -Path $kpsToolDir -Force | Out-Null
Copy-Item -LiteralPath .\tools\kps-migrate.php, .\tools\Migrate-Kps.ps1 -Destination $kpsToolDir -ErrorAction Stop
```

## One-time profiles

```powershell
& "$env:LOCALAPPDATA\KPS\MigrationTool\Migrate-Kps.ps1" -Environment staging -Setup
& "$env:LOCALAPPDATA\KPS\MigrationTool\Migrate-Kps.ps1" -Environment production -Setup
```

Setup asks for the host, full migrator username and CA path once for each environment. Port 4000 and database kps_internal are fixed. Production Setup offers the existing staging CA path as a default. Copy the exact username case from TiDB; do not append @% or SQL quotes. Internal endpoint/account details are deliberately absent from repository source. Profiles are workstation-local JSON with CA hash; no passwords. Updating a profile or moving the CA requires -Setup again. Do not commit profiles.

## Daily usage

Run from repository root (or pass -RepositoryRoot). The tool fetches staging for staging and main for production. The tracked local backend must match that release; if it differs, update through the normal Git workflow while preserving local edits. Installed vendor packages must be compatible with that release's composer.lock. StatusOnly connects through PDO without bootstrapping Laravel.

```powershell
& "$env:LOCALAPPDATA\KPS\MigrationTool\Migrate-Kps.ps1" -Environment staging -StatusOnly
& "$env:LOCALAPPDATA\KPS\MigrationTool\Migrate-Kps.ps1" -Environment staging
& "$env:LOCALAPPDATA\KPS\MigrationTool\Migrate-Kps.ps1" -Environment production
```

The ordinary migration command authorizes **all pending migrations from the selected release**. It prints the target, release SHA and pending names. Review `-StatusOnly` first. Each invocation asks for the selected environment's migrator password once. The password goes through child stdin and is excluded from arguments, .env, profiles and receipts. Managed strings may remain in memory until garbage collection.

## Optional website consultation permissions

Only `WebsiteLeadPermissionSeeder` is supported. The release must include `2026_12_18_000000_add_website_lead_workflow` and the local tracked backend must match. Use the same TiDB migrator account for both steps. Seeding reads `roles`, `permissions`, `role_permissions` and `migrations` and needs INSERT on `permissions` and `role_permissions`. It does not create accounts, change passwords, change the WordPress route or send mail.

```powershell
# Read-only preview of pending migrations, missing permission definitions and individual grants
.\tools\Migrate-Kps.ps1 -Environment staging -Seeder WebsiteLeadPermissionSeeder -StatusOnly

# Choose ONE write command after reviewing the target and the plan.
# Seed only. Stops before writing if migrations are pending.
.\tools\Migrate-Kps.ps1 -Environment staging -Seeder WebsiteLeadPermissionSeeder

# Or apply ALL pending release migrations first and then seed, with one password prompt.
.\tools\Migrate-Kps.ps1 -Environment staging -MigrateFirst -Seeder WebsiteLeadPermissionSeeder
```

Each write command displays its own preview before requesting confirmation. Type `SEED staging` for grants only or `MIGRATE+SEED staging` if migrations are included. A complete target needs no write or confirmation. For production, the tool selects `origin/main` and the production profile and requires the corresponding confirmation. Recheck the displayed environment, account and release SHA.

The tool verifies 13 grants. Owner, Admin and Sales Manager have view, manage and receive at organization scope. Executive Assistant has view and manage at organization scope. Sales Staff has view and receive at own scope. Missing roles or conflicting scopes stop the operation for review. The seeder preserves existing records and checks all expected grants inside a transaction before commit.

DDL commits independently of permission seeding. If the receipt says `migrated_seed_incomplete`, check `-Seeder WebsiteLeadPermissionSeeder -StatusOnly` again and run the seed-only command after resolving the reported issue. An updated grant plan requires a new review.

## Safeguards

Safeguards: verified TLS and CA hash; exact authenticated account; existing baseline of at least 24 unique migration rows; reject unknown names, gaps or duplicates; pinned remote SHA and file checksums; plan/execute ledger comparison; stop on first failure; postflight no pending ledger entries. Schema-specific/manual migrations still need their own reviewed preflight/postflight and any backup/writer freeze required by their runbook. This tool does not replace those requirements. Ledger success alone does not prove arbitrary schema/data correctness.

A local file lock per environment prevents overlap on this workstation. **No cross-machine lock**: use one migration operator at a time. TiDB DDL is not rollbackable as a group. If execution fails midway, earlier successful DDL remains. Inspect schema and ledger before retrying; never insert ledger rows or drop columns merely to clear an error. Generic runner errors expose only SQLSTATE/code; use restricted application/DB logs for detailed diagnostics.

Receipts: `%LOCALAPPDATA%\KPS\MigrationTool\logs`. Contain environment, pinned SHA, pending/applied names and outcome, no credentials or raw SQL. After failure, pending records the attempted scope; inspect the live ledger for the subset applied. Installation and Setup never execute migrations.

## Verification

Run `php tools/test-kps-migrate.php` for offline plan checks, `php tools/test-kps-seeder.php` for the real seeder on in-memory SQLite and `pwsh -NoProfile -File tools/Test-Migrate-Kps.ps1` for the launcher with simulated credentials, Git and PHP. These checks do not connect to TiDB.
