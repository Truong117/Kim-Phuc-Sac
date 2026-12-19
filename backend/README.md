# KPS Internal System Backend

Laravel 12 API backend for KPS Internal System. Authentication V1 uses Laravel Sanctum first-party SPA authentication with Laravel's server-side session and cookies; the frontend does not receive or store bearer tokens.

## Requirements

- PHP 8.2 or later
- Composer 2
- PHP ZIP extension or a Composer-supported archive extraction tool
- SQLite for the default local setup
- MySQL/TiDB for isolated staging and production environments

SQLite in-memory is used by the automated tests.

## Local setup

From the repository root:

```bash
cd backend
composer install
# Fresh clone only, after confirming .env does not exist:
if [ ! -e .env ]; then
  cp .env.example .env
  php artisan key:generate
fi
```

On PowerShell, use `if (-not (Test-Path .env)) { Copy-Item .env.example .env; php artisan key:generate }`. If `.env` already exists, do not copy over it or regenerate `APP_KEY`; back it up outside the repository and follow the one-time conversion procedure in [Environment and Deployment Safety](../docs/ENVIRONMENT_DEPLOYMENT_SAFETY.md). Never commit `.env` or real credentials.

The example configuration uses a local SQLite database. Create `database/database.sqlite`, then verify that `.env` contains `APP_ENV=local`, `KPS_DATABASE_ENVIRONMENT=development`, `DB_CONNECTION=sqlite`, and a local `DB_DATABASE` path. Only after confirming that target may you initialize the local schema and start the API:

```bash
php artisan migrate
php artisan serve --host=localhost --port=8000
```

Do not copy TiDB or production credentials into a development `.env`. Migrations are never an implicit application startup step. Staging and production migrations require a separately approved pre-deploy/one-off operation. See [Environment and Deployment Safety](../docs/ENVIRONMENT_DEPLOYMENT_SAFETY.md) for the environment matrix, Render/Vercel runbook, private object storage, and prohibited production operations.

Use this hostname convention consistently during development:

- Frontend: `http://localhost:5173`
- Backend: `http://localhost:8000`

The example environment config allows only that frontend origin, identifies `localhost:5173` as a Sanctum stateful domain, and enables credentialed CORS. The runtime environment guard is mandatory: local/development accepts only SQLite or MySQL on an explicit loopback host and rejects every non-empty `DB_URL`. It is not possible to opt a local process into a remote database through an environment flag. Production must provide environment-specific values for `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_DOMAIN`, and `SESSION_SECURE_COOKIE`; do not hard-code production domains or secrets in source.

For the default Vercel/Render vendor domains, the supported flow is a same-origin Vercel proxy for `/api` and `/sanctum`; direct cookie authentication between unrelated `vercel.app` and `onrender.com` sites is unsupported. A custom-domain alternative is valid only when frontend and API are sibling subdomains with a deliberately shared cookie domain. See the deployment runbook before changing this topology.

## Authentication endpoints

```text
GET  /sanctum/csrf-cookie
POST /api/auth/login
GET  /api/auth/me
POST /api/auth/logout
```

The frontend must request the CSRF cookie before login and send cookies with every auth request. `/api/auth/me` and `/api/auth/logout` require `auth:sanctum`. There is no public registration endpoint.

## Create a local development user

Create accounts only in your local database. Do not commit seed credentials.

```bash
php artisan tinker
```

Then create a user using a unique local email and a password chosen at the prompt/session:

```php
use App\Models\User;
use Illuminate\Support\Facades\Hash;

User::create([
    'name' => 'Local Developer',
    'email' => '<your-local-email>',
    'password' => Hash::make('<your-unique-local-password>'),
]);
```

Do not reuse a real production password.

## Health check

```http
GET /api/health
```

Expected response:

```json
{
  "status": "ok",
  "service": "kps-backend"
}
```

## Current scope

### Optional WordPress consultation integration

Render terminates public HTTPS before this image's HTTP Caddy listener. For signed WordPress ingress only, opt in with `KPS_WEBSITE_LEADS_TRUST_RENDER_PROXY=true`, pin `KPS_WEBSITE_LEADS_RENDER_HOST` to the exact service `*.onrender.com` hostname, and set `KPS_WEBSITE_LEADS_TRUSTED_PROXIES` to the independently verified proxy IP/CIDR list. The default is off with no trusted hops. The middleware accepts only exact `X-Forwarded-Proto: https` from a matching hop on the pinned ingress host, trusts no forwarded host/client-IP headers, and restores proxy state after each request. Wildcards and zero-prefix catch-all networks are rejected. Keep the HTTPS guard enabled.

The integration defaults to disabled. The customer tabs require the existing CRM migrations and `2026_12_15_000000_create_website_leads.php`. For a target with these already installed, run the following from `backend` after verifying the environment. The dedicated seeder only adds missing grants. Do not reseed all permissions during a release.

```sh
php artisan migrate --path=database/migrations/2026_12_18_000000_add_website_lead_workflow.php --force
php artisan db:seed --class=WebsiteLeadPermissionSeeder --force
```

The migration preserves existing requests, mail payloads and routing. Until it runs, WordPress ingress and delivery continue, request details are readable and the internal workflow is read-only. No new variables are required. Configure the `KPS_WEBSITE_LEADS_*` values from the environment examples for new installations. The secret must be at least 32 characters and must differ by environment.

The fixed organization/source and current employee eligibility are resolved on the server. The signed WordPress `status` and `configure` actions expose only eligible recipients; route changes use `expected_revision` and never reassign previously assigned leads. Requests without an eligible owner are retained in `waiting_assignment` and assigned when a valid route is configured.

For each POST `/api/inbound/wordpress/{status,configure,consultations,receipts,process}`, send `X-KPS-Key-Id`, `X-KPS-Timestamp` (Unix seconds), and `X-KPS-Signature` (lowercase hex SHA256 HMAC of `timestamp + "\n" + method + "\n" + exact path + "\n" + SHA256(raw JSON body)`). Requests require TLS, a matching database environment marker, a 300-second timestamp window, and bodies of at most 32 KiB. Event UUID plus server-owned source provide durable idempotency independently of this signature window.

`website-leads:process --limit=3` processes due mail. Configure a real scheduler to run it every minute, or have the WordPress connector call the signed `process` endpoint (one item per call). A web deployment alone does not establish a scheduler. `accepted` means Gmail returned a provider ID, not confirmed inbox delivery. Ambiguous sends and interrupted workers become `unknown` and are never automatically resent; definite rate limits retry at most three attempts.

Mail requires the existing Gmail API connection for `kimphucsac@gmail.com`, a matching connection fingerprint, and all website/mail feature switches. Non-production delivery is restricted to the server-configured `KPS_WEBSITE_LEADS_TEST_RECIPIENT`, labels all records/messages TEST, and suppresses Cc to other addresses. Production uses the designated employee and Cc `kimphucsac@gmail.com`. A disabled or changed employee/address prevents pending delivery. The existing internal compose outbox and actor permissions are unchanged.

The authenticated `/api/website-leads` endpoints and internal notification links require `leads.website.*`. Sales staff see only assigned requests. OWNER, ADMIN, SALES_MANAGER and EXECUTIVE_ASSISTANT can manage requests across KPS. The assistant's new view and manage grants do not add a WordPress mail recipient. Spa roles receive no website permissions. Lists and counts respect this scope, while CRM links also require the appropriate customer permissions.

Manual assignment changes a single request. A first assignment of a deferred `waiting_assignment` request requires a WordPress-eligible recipient and queues the original email once. Changing ownership is blocked during `queued` or `sending` and after linking a customer. Reassignment after a terminal mail result creates an internal notification only. The default WordPress route and previous delivery receipts remain unchanged. Both completed and declined consultations appear as `COMPLETED` to WordPress v1. Internal details retain the distinction and include the history of manual changes from this release onward.

- Implemented: Laravel foundation, MySQL configuration, public health endpoint, Sanctum session/cookie authentication, login, current-user lookup, logout, CSRF and credentialed CORS.
- Planned separately: authorization, roles, permissions, profile management, password reset, organization structure, CRM, AI, and external integrations.
