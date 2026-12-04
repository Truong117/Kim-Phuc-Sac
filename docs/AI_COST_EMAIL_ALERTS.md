# AI cost email alerts and manual Billing checkpoints

This feature keeps the existing work-report content deduplication, retry limits and uncertain-outcome gates. It adds metadata accounting and notifications; it does not add a daily stop limit or change report prompts/layout/detail.

## Balance source and accounting

KPS does **not** fetch the prepaid credit balance from OpenAI Billing. The documented organization Costs API reports usage costs, not the current cash/credit balance: <https://developers.openai.com/api/reference/resources/admin/subresources/organization/subresources/usage/methods/costs>.

In **Chi phí AI → Email cảnh báo và số dư AI ước tính**, enter the balance currently displayed in Billing. After a top-up, enter the **total balance after top-up**, not the top-up amount. Each submission appends an immutable checkpoint with server time, author, note and the current KPS charge-ledger total. It replaces the calculation's reference balance; it never adds the same deposit twice. Browser double-click/lost-response recovery reuses the same persisted request key and cannot reset the checkpoint after later spend.

The displayed calculation is:

    estimated remaining = last manually entered balance − KPS charges recorded after that checkpoint
    estimated available = estimated remaining − reservations for running requests

Amounts are stored in integer microUSD. Live reservations and charges lacking full measured usage are shown separately. A 7-day-old checkpoint is marked for another Billing check. Other applications/environments sharing Billing, expiring/free credits, refunds, price estimates and provider adjustments can make this estimate differ from the real Billing balance. Update the checkpoint after checking Billing. This is a reminder aid, not an authoritative balance or an enforceable credit limit.

The gateway appends an `ai_cost_charge_entries` row in the same transaction as each settlement, keyed by usage record plus reservation version. Successful calls, known failures and stale conservative settlements are covered; cache reads and domain rejection do not charge again. All features using this gateway are included, scoped to organization and environment. The hook does not change existing budget math or execution decisions. Multiple paid executions sharing one overwritten usage row remain separate ledger entries. A multi-attempt request with incomplete earlier usage is conservatively marked uncertain.

No historical attempt costs are invented or backfilled. For the anomaly baseline only, old usage records with no ledger row contribute their last recorded estimate. A manually entered checkpoint starts against the new ledger at the instant it is saved. Checkpoints lock the same environment's budget periods before taking the ledger reference, so in-flight settlements are accounted for on one side of the checkpoint.

## Alert rules and recipients

Alerts default **off** per organization/environment. Authorized company-wide AI cost managers (Owner/Admin/Executive Assistant with the existing AI and report permissions) can configure them. Recipients are automatically the active Admin and Executive Assistant users in that organization with real registered email addresses and the same company-wide AI cost access. Owner is not added solely for being Owner. Duplicate addresses receive one copy. Each message is individual; no recipient list is disclosed in CC/BCC.

Defaults, editable in the UI:

- Daily anomaly minimum: USD 1; multiplier: 3× the mean of the previous seven completed Vietnam calendar days. Both conditions must be met. If fewer than three days contain spend, use the absolute USD threshold and explain the limited baseline in the email.
- After a daily anomaly, send another alert only when spend doubles since the prior alert and at least 60 minutes have elapsed; at most three anomaly alerts per Vietnam day.
- Low estimated available balance: USD 5; critical: USD 2. Send once per level/checkpoint. Jumping directly below critical produces one critical notification; it does not also send a lower warning.

Emails contain the rule, recorded day cost/baseline when relevant, checkpoint time, estimated balance, reservations, uncertainty amounts and a first-party link back to Chi phí AI. They explicitly state that the balance is estimated and that this is not a determination of duplicate activity. No model is invoked to detect, compose or send alerts.

The existing Gmail connection, encrypted outbox, retry policy and unknown-send handling are reused. Authorization, environment, recipient email, connection revision and enabled state are rechecked before sending. Unknown mail outcomes are not automatically resent. A new Billing checkpoint cancels unsent low-balance warnings from the previous checkpoint. Disabling alerts pauses their pending mail; re-enabling does not send alerts from a previous activation. The UI shows accepted/attention counts; provider acceptance does not prove inbox delivery or reading.

## Rollout

1. Review/merge the PR through staging, then run migration `2026_12_04_000000_create_ai_cost_alerts.php` using the existing migration tool or `php artisan migrate --force`. It creates five additive tables. No permission seeder or new key/package is required.
2. Deploy and restart the service/worker using the existing deployment flow. Before the migration exists, the cost page remains readable and the monitor is a no-op. Do not remove populated history to roll back; turn alerts off instead.
3. The independent supervised checker defaults to `AI_COST_ALERTS_SCHEDULER_MODE=embedded`. It checks at roughly 5-minute intervals, with bounded mail processing. For a separate scheduler use `external` plus Laravel scheduling; `off` disables automatic checking. Never run both scheduling modes. Suspended/free service instances and mail/provider problems can delay checking/delivery.
4. Confirm the existing Gmail integration is connected, open the alert settings, inspect the automatically selected recipients, set thresholds, enter a fresh Billing checkpoint and explicitly enable alerts.

`php artisan ai-cost-alerts:tick` performs checks **and may send configured alert emails**. It does not call OpenAI. Do not use it as a read-only production test. Opening/reloading the UI is read-only; saving a checkpoint or settings does not itself send mail. No production mail or paid model calls were used in regression testing.

The five tables are `ai_cost_charge_entries`, `ai_cost_alert_settings`, `ai_cost_balance_checkpoints`, `ai_cost_alerts`, and `ai_cost_alert_deliveries`. Financial snapshots/notes and mail payloads are encrypted where they contain message text. History and estimates are scoped by organization/environment and use the existing company-wide AI-cost permission gates.
