# AI wallet and cost alert email

The wallet in **Chi phí AI → Ví số dư AI** follows the approved neutral horizontal layout. It keeps existing report-content deduplication, retry restrictions, uncertain-outcome gates and budgets. It does not change report prompts, content or layout, and does not initiate model calls or payments.

## Manual balance and wallet movements

1. **Thiết lập số dư ban đầu / Đối chiếu số dư Billing**: enter the actual total shown in Billing and a reason. KPS records a new absolute reference and its difference from the previous estimate. Previous charges and manual movements remain intact.
2. **Ghi nhận nạp thêm**: first complete the payment on OpenAI Billing, then enter only the amount added. For example, an estimated USD 1.20 plus a USD 10 payment becomes USD 11.20 before reservations. This is a record of a payment already made; it does not charge a card or send money to OpenAI.
3. If KPS and Billing differ, reconcile again using the actual Billing total. For example, USD 11.20 reconciled to USD 10.95 records a USD -0.25 adjustment. No expense ledger row is edited or removed.

Top-ups calculate from the latest SERVER balance while holding the existing organization and budget-period settlement locks. Usage recorded after the form opened is deducted before adding the payment. The expected manual checkpoint prevents a stale form from overwriting a different manual movement. Reload and review a conflict before saving again.

Each manual movement appends a checkpoint containing kind, original input, previous balance, signed adjustment, resulting balance, charge-ledger reference, server time, author and encrypted note. UUID receipts are scoped to organization/environment and checked before stale-reference checks. Reusing the same receipt cannot add a top-up twice or erase later spend. Changing its amount, kind, author or note is rejected. Pending browser receipts are scoped to user/organization and survive reload; an uncertain response must be recovered before another movement.

The legacy `/checkpoints` endpoint retains absolute-balance semantics for compatibility; it never interprets an entered total as an incremental payment. New UI actions use `/wallet-transactions` with explicit kind and expected checkpoint.

## Accuracy and history

    estimated remaining = latest checkpoint balance − subsequent KPS charges
    estimated available = estimated remaining − reservations for running requests

Amounts are stored and calculated as integer microUSD. Wallet and email presentation uses two decimals; rounding does not modify recorded charges, balances or alert thresholds. The full cost dashboard retains its more precise expense presentation.

Top-ups preserve the last actual Billing verification time and any charge uncertainty since that verification. Only reconciliation renews the Billing verification reference. After seven days, the UI recommends another check. Reservations are shown separately and are not treated as spent money.

History merges immutable charges and manual movements, paged by stable ledger sequence and checkpoint ID (20 entries per page). It shows actor, time, note and before/after balance where known. Earlier charges before wallet setup have no invented remaining balance. Legacy checkpoints lacking adjustment metadata show the absolute reference without inventing a delta. Organization and deployment environment scope every history query. Read endpoints use private/no-store responses.

KPS does not synchronize the prepaid credit balance from OpenAI Billing. Shared balances used by other apps/environments, expiring credit, refunds, provider adjustments and estimated pricing can cause differences. Manual reconciliation restores the reference at save time; future deductions remain estimates. Neither wallet reads nor movements invoke AI or send email themselves.

## Cost ledger and access

The existing gateway appends one `ai_cost_charge_entries` row per usage record/reservation version within its settlement transaction. Cached results and domain-level rejections do not append another charge. Multiple executions sharing a usage record remain separate charge entries; missing earlier usage remains marked uncertain. This change leaves gateway execution decisions and deduplication code untouched.

Wallet access uses the existing company-wide AI cost permissions and Owner/Admin/Executive Assistant gate. It does not grant access to HR or staff. Alert email recipients remain active Admin and Executive Assistant users with valid registered emails and company-wide cost access; Owner is not added just because of the Owner role. Duplicate email addresses receive one copy, with no recipient list in CC/BCC.

## Alert behavior

Alerts default **off**. The settings and delivery history remain below the wallet in a collapsible section. Defaults can be changed:

- Daily anomaly: at least USD 1 and 3× the average of the previous seven completed Vietnam calendar days. With fewer than three active days, use the absolute threshold and explain this in the email.
- Repeat daily anomaly only after spend doubles, at least 60 minutes later, and at most three times/day.
- Estimated available balance warning at USD 5; critical at USD 2. Each level sends once per checkpoint; entering critical directly does not additionally send the lower warning.

A new manual reference suppresses unsent low-balance messages from an older checkpoint. Existing outbox, Gmail integration, recipient rechecks, delivery rules and unknown-send handling are retained. Alerts do not stop AI processing. Email is composed from saved metadata, without model calls, and identifies the balance as an estimate.

## Rollout

1. Review/merge via staging. Run both additive migrations through the existing migration tool or `php artisan migrate --force`: `2026_12_04_000000_create_ai_cost_alerts.php` creates five tables; `2026_12_04_010000_add_ai_wallet_transactions.php` adds wallet audit columns and a ledger sequence index. If the first migration was already applied, run only the pending extension; do not re-create tables.
2. Both migrations are in the reviewed bootstrap manifest (steps 49–50) and acceptance-fixture schema checks. Missing wallet columns leave existing report/cost functionality available and the alert checker a no-op. Older backend responses during separate frontend/backend deployments display the migration message instead of crashing the cost page.
3. Deploy/restart through the existing flow. No new package, key or external paid service is needed. The existing independent checker defaults to `AI_COST_ALERTS_SCHEDULER_MODE=embedded` and checks about every five minutes. Use `external` with Laravel scheduling or `off` if required; do not run both schedulers. Suspended instances or provider failures can delay mail.
4. Check Gmail connection and recipients, initialize/reconcile the actual Billing balance, set thresholds and explicitly enable alerts.

`php artisan ai-cost-alerts:tick` can send configured alert email; it is not a read-only production test. Opening/reloading the wallet is read-only. Do not roll back populated financial audit columns or tables; the migrations refuse that rollback. Disable alerts when needed.

Regression tests use fake outgoing HTTP, isolated SQLite and mocked browser APIs. No production data, real mail, paid AI calls, merges or deployments are performed as part of verification.
