# AI cost monitoring

`/ai/costs` reads `GET /api/ai/costs`. Opening, filtering, paging and refreshing only read KPS database metadata. They do not call OpenAI, dispatch jobs, settle expired reservations, or change budgets. There is no token fee for these reads; they use the existing app/database resources. No new key, provider API, environment variable, migration or scheduled poll is needed.

Access: active KPS OWNER, ADMIN or EXECUTIVE_ASSISTANT with `ai.insights.view` and organization/all scope for `reports.view`. Both navigation and API enforce this boundary. HR/staff cannot gain access through a generic report permission. Usage is constrained to the active organization, current application environment and OpenAI provider. Shared environment-wide budget ledgers are never returned.

The default range is the current month to today in Asia/Ho_Chi_Minh. Historical dates are allowed, up to 93 inclusive days per query; future/reversed dates are rejected. Feature/model filters apply to all metrics and the recent-record list. That list has 20 records per page. Daily boundaries use UTC conversions on the server, without database-specific timezone functions. Small selected metadata columns are streamed for aggregation; encrypted payloads and request fingerprints are never selected or decrypted. Responses use `private, no-store` and the UI refreshes only on explicit actions.

## Meaning and limitations

- Costs are integer micro-USD stored by the gateway, never repriced using today's settings. Running reservations remain separate from settled estimates.
- Each usage record represents an idempotent request/cache entry, **not** one provider call or one complete report. Cached reads don't add records. A report may involve multiple employee/summary requests.
- `attempts` is the gateway's accumulated recorded attempt counter. It may omit in-flight calls or calls interrupted before settlement. Multiple attempts or reservation versions indicate a retried record, not a proven duplicate source or duplicate charge.
- The existing row retains the latest attempt's token/cost fields and start time. Retries may overwrite earlier values and move the row into another date range/month. The dashboard cannot reconstruct lost history. Missing usage is shown as unknown, not presented as measured zero.
- Timeouts or missing usage can be charged conservatively to the internal budget; other cases may have no recorded cost. Cached input-token discounts aren't separately stored. Therefore this sum can be above **or** below provider Billing; it is not an invoice, remaining provider balance, or complete cumulative monthly spend.
- Requests outside this shared gateway and other projects/provider keys do not appear. Reconcile actual charges in OpenAI Billing using the same provider/project and time range. Improving future accounting with immutable per-attempt telemetry or direct Costs API reconciliation would be a separate change.

Verification covers role/scope/membership denial, organization/environment isolation, inclusive VN dates and UTC month edges, integer sums including failed/rejected records, missing vs zero usage, reservations/retries, filters/pagination, and repeated reads without writes/HTTP calls/jobs. Mocked browser tests cover the actual route, forms, refresh, paging, errors, access and mobile layout.
