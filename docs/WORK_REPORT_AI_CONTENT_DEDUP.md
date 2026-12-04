# Work report AI: prevent duplicate paid work

Applies to management AI analysis for daily, weekly and custom monthly ranges. Existing authorization, source snapshots, report layout, evidence checks and output detail remain in place. Personal reports continue reading their permitted saved results.

## Reopen an equivalent analysis

Allocation takes the organization's existing row lock. Requests with the same organization, effective permission scope, period, department, source hash, content configuration and normalized feedback reuse a saved completed, active, partial or failed analysis. A new button UUID or a different manager does not allocate another run. Each regeneration operation keeps its own durable receipt for recovery and conflict detection.

Summary-only regeneration also compares the exact preserved employee inputs and results. It cannot masquerade as a full regeneration. Old full revision fingerprints are recognized without rewriting history. Monthly budget changes do not change content identity; the current monthly cap still governs fresh paid work.

## Reuse individual work

New source versions search earlier compatible runs for exact validated employee inputs, including successful parts inside otherwise failed runs. Unchanged parts are copied with provenance and zero new cost. Model, instructions, schema, privacy/source policy and other frozen contracts remain checked. Existing valid results can be reused after an output-cap change.

The provider also uses a content key independent of run, unit and requester IDs. It includes environment, scope, period and stage; the gateway additionally hashes model, instructions, exact prepared input, schema and output limit. Organization and feature are part of the database lookup. Cache reads happen before budget reservations and still pass evidence/inventory validation. Reusing a cached response records zero new tokens/cost and links its original usage record.

## Shared retries and uncertain outcomes

- Known rejected output has a shared content execution limit: the lower of the saved/current unit-attempt policy, constrained to 1–3 (default 2). The gateway's reservation version enforces it under budget/usage locks. Legacy employee attempt history carries into new source versions without counting copied history twice.
- An equivalent in-flight unit waits on the asynchronous queue. Waiting refunds its claimed attempt and any reservation made by that waiting unit; it does not send another provider request. The synchronous test/development queue returns a retryable busy failure instead of recursively redispatching.
- A timeout, interrupted worker, stale gateway record, undecipherable cached result or ambiguous server failure blocks paid replay of that content pending reconciliation. Guarded work-report calls do not automatically retry HTTP 5xx. Ordinary 429 handling and other feature policies remain unchanged.
- Successful employee parts remain readable. Explicit retry handles eligible known failures only. Opening history, refreshing a page and reusing an equivalent analysis do not call the model.

Unknown outcomes require investigation of usage records and provider logs before a targeted recovery is designed. This PR adds no blanket reset command or automatic release of uncertain charges. Internal conservative cost estimates remain separate from provider Billing.

New source content, feedback or model/prompt changes can legitimately require paid work. This is duplicate prevention, not a daily monetary cap. Existing per-run and monthly budgets remain enforced; no new financial limits are chosen by this change.

## Daily normalization diagnostics

The production rejection reported as usage #1500003 was a completed provider response rejected during local `bind_redacted` evidence binding. Existing logs do not preserve the rejected payload, so its precise bad reference cannot be reconstructed. No paid rerun was used to diagnose it.

Daily evidence validation now emits fixed reason codes and numeric structural locations through the existing warning log: malformed reference, wrong item/report, invalid/empty source field or unsupported metric quantity. It does not log source text, model output or credentials, and does not relax any evidence checks. A future recurrence can be pinpointed from these diagnostics.

## Release and verification

No new migration, package or secret is needed. Deploy the application and restart its AI worker through the existing deployment flow after review. No production data backfill is performed. Existing queued employee attempts also check their original legacy gateway identity before a paid retry where that history is available.

Regression coverage uses fake HTTP responses only: cross-manager/UUID/day-week-month reuse, completed and partial history, exact employee/final-summary gateway cache reuse with no available budget, concurrent worker waiting, bounded invalid-content retries across run IDs, timeout/5xx blocking, other-feature compatibility, daily diagnostic reasons, and browser reuse/error messaging. Tests incur no OpenAI charges.
