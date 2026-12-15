KPS Lead Connector — STAGING ONLY — version 0.1.0

Scope
This package listens only to the explicit kps_consultation_recorded action after the
existing form handler has successfully saved a private kps_consultation record. It does
not replace the form, register a public endpoint, modify UX Builder, scan old leads on
activation, send mail directly, or change the existing WooCommerce PDF link hook.
No live installation, API request or email is asserted by this workspace package.

Runtime prerequisites
- WordPress with the current KPS theme and existing kps_consultation private post type.
- PHP7.4+; HTTPS outbound requests to the single pinned staging API host.
- KPS_LEADS_ENVIRONMENT = staging (constant or server environment variable).
- KPS_LEADS_API_URL = https://kps-api-staging.onrender.com (origin only).
- KPS_LEADS_KEY_ID and KPS_LEADS_SECRET from the scoped backend integration setup.
- KPS_LEADS_TEST_RECIPIENT is required and must be a valid, explicitly authorized test
  mailbox configured privately on the server. There is no address default in the plugin.
  Secret must be32–512bytes. Never put real credentials in this package, git, UX Builder,
  browser JavaScript, public directories or chat/tool output. Constants override env.
- Backend status must confirm source wordpress_staging, environment staging, schema1,
  From kimphucsac@gmail.com and exactly the private server-configured test recipient. Backend alone
  owns assignment rules, the Gmail sender connection, internal notices and email outbox.
- No admin form can select an arbitrary API URL, recipient email or user directory.
- API frontend_url must be HTTPS and configured before handshake/receipt links work.

Required bridge in existing theme (root applies separately after reviewing current source)
Immediately after successful wp_insert_post and its error check, before redirect:
do_action('kps_consultation_recorded', $id, array(
 'name'=>$name, 'phone'=>$phone, 'product_slug'=>$choice,
 'product_name'=>$product_name, 'consent'=>true,
));
Do not attach this action to generic save_post or replay old records. Do not remove the
WooCommerce product PDF hook also present at the bottom of inc/consultation.php.
The plugin never performs HTTP on the visitor's form action: the original private lead
is already durable; the explicit bridge saves the immutable event snapshot and queue.

Stored data / recovery
Per-record private metadata:
_kpslc_event: version, staging source/environment, immutable JSON event body and SHA256.
_kpslc_state: pending/retry/sent/blocked/review, attempts, next_at, safe error, receipt.
_kpslc_status/_kpslc_next/_kpslc_poll are queue/poll indexes. Event contains the original
name/phone/product/consent and event UUID; all staging events are explicitly is_test=true.
Body is never reconstructed from later post edits. Retries keep identical UUID/payload.
Every write is read back before network use. If snapshot cannot be written, the original
lead remains in Lịch tư vấn and a warning is recorded; it is not silently backfilled.
A durable snapshot with partially missing state is picked up safely by the worker.
Private WP options store settings, safe scoped status, atomic locks and admin TEST-token
deduplication. No options/meta are exposed through a public plugin route or REST API.

Worker
Activation starts a60second WP-Cron schedule, with sync and email processing OFF.
WP-Cron depends on page loads unless the host runs it through a system schedule.
Global/record locks use add_option uniqueness and compare-and-swap for stale ownership;
expired owners cannot delete a replacement lock. Global lease90s, per-record lease60s.
Each tick: one signed status check, up to3 due lead sends, optional one mail-processing
request, up to20 receipt IDs. HTTP timeout5s, TLS verification on, redirects off,
64KiB response cap; no key/response body is placed in UI errors or logs.
HTTP timeouts/408/429/5xx use bounded backoff (60s,5m,15m,1h,3h,6h,12h; 8attempts total
then manual review). Numeric Retry-After is respected up to24h. HTTP401/403 blocks
automatic runs and shows an admin warning until an explicit connection check succeeds.
HTTP409 requires review; no new event is silently generated. Manual retry is only for
retry/blocked/review, never for acknowledged records. Backend event deduplication is
required: a timeout after backend commit must return the same receipt on retry.

HMAC contract
Signed POST only to /api/inbound/wordpress/{status,configure,consultations,receipts,process}.
Headers: X-KPS-Key-Id, X-KPS-Timestamp, X-KPS-Signature.
Signature = hex HMAC-SHA256(timestamp + newline + POST + newline + exact path + newline
            + lowercase SHA256(raw JSON body), secret). No query strings or redirects.
status/process bodies are{}; receipts response is {data:[receipt,...]}, not a wrapper
inside data. Receipt IDs are max20 IDs already acknowledged by this
integration. Scope/env/recipient guards precede consultation/configuration sends.

Admin
Lịch tư vấn > Kết nối nội bộ; manage_options required, with nonces and POST-only writes.
- Yêu cầu: transfer status, read-only receipt/mail status and same-frontend-origin link;
  care/assignment workflow is not edited in WordPress. Existing old lead list is retained.
- Cấu hình: pause/resume sync without dropping records; separate TEST mail switch;
  backend-scoped eligible assignee dropdown, optimistic revision guard and confirmed
  backend readback; From/Cc read-only. No independent WP assignment rules are saved.
- Kiểm tra: no-send status check, schedule visibility, synthetic TEST creation with
  duplicate-click token; known recipient displayed. A new TEST uses0000000000 and clearly
  labelled fake data. It is queued, not sent synchronously.
TEST mail switch is OFF by default and cannot be enabled while backend mail_ready=false.
Only backend /process is triggered by this plugin when enabled; this switch does not
disable another backend worker/scheduler. Backend KPS_WEBSITE_LEADS_MAIL_ENABLED is
the authoritative mail enable/disable control. Backend must independently enforce
the staging-only server-configured target and suppress actual Cc. Provider acceptance is not proof of Inbox
delivery; verify Inbox/Spam when root performs the explicitly authorized mail test.

Installation / rollback (root performs, not this package)
Use the release ZIP or copy only runtime plugin files, excluding tests/build helpers.
Install on Local staging, never production. Configure server credentials securely, add
the explicit bridge in the current theme, activate and check status without sending.
Select only an eligible staging owner; enable sync for new synthetic tests. Do not enable
mail processing until the permitted mail test. Verify WP record→backend lead/assignment/
notice and then authorized TEST email. Keep production pattern/Founder corrections when
rebasing the theme; local and production currently have known differences.
Pause sync first if rollback is needed. Deactivation clears only this plugin's cron event;
records/snapshots/queue/settings remain. Removing the optional bridge restores local-only
intake. Do not delete leads, replay all old leads, import a stale DB or reset production.
This binary intentionally cannot target production; any future production release needs
an explicit environment/hostname/source design and a separate review.

Tests
tests/run.php is CLI-only and uses isolated mocks: no WP bootstrap, real HTTP, DB or mail.
Run with PHP CLI. tests/results.json records coverage and hashes. Source directory AGENTS
was read for applicability; it applies to the sibling frontend source tree, not this PHP
plugin. No additional AGENTS applies to the owned wordpress/kps-lead-connector directory.
