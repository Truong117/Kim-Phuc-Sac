# Facebook synchronization: identifying and isolating unavailable posts

Page analytics and report-linked social metrics share one tracking decision per Page connection and Facebook post ID.

## Operator workflow

1. Apply migration `2026_11_19_010000_create_facebook_post_tracking` (M46 on this branch) before deploying the backend and frontend in each environment. Existing posts and samples need no backfill.
2. In **Phân tích MXH**, select the Page. Read the reason, earliest retry time and remaining automatic attempts. For a paused Page, **Khôi phục đồng bộ** uses the same permission and endpoint as **Đồng bộ Page**. Wait for the displayed cooldown. For a blocked connection, check Page access and reconnect in **Tích hợp** first. A completed analytics cycle resumes sampling. Syncing report links in **Tích hợp** does not resume analytics.
3. Expand data status to see unreadable or stopped posts for the selected Page. The employee assigned to the Page can select **Ngừng theo dõi**, optionally choose a reason, and confirm. A reason appears beside the stopped post only when the employee chose one. Earlier versions assigned the same reason to every stop, so those posts show only their tracking status and stop time. Select **Theo dõi lại** to resume sampling.
4. Search production application logs by `facebook_metrics.post_failed`, `facebook_metrics.post_skipped`, `facebook_metrics.page_probe_failed`, or `facebook_analytics.provider_failed`. For report-linked metrics, also search `social_metrics.provider_failed`.
5. Match `entry_id`, `external_id`, `post_url`, and (for analytics) `run_id` / `batch`. Provider diagnostics contain `operation` (`reactions`, `comments`, `insights`, or `published_posts`), `http_status`, `provider_code`, `provider_subcode`, a bounded/redacted `provider_message`, and `provider_trace_id`. No raw response, Authorization header, token, proof, cursor, or exception trace is logged.

## Admin alerts and recovery checks

On the first pause of an incident, the social worker queues an alert for active ADMIN members of the same organization who can view that Page. The existing Gmail connection and `KPS_MAIL_ENABLED` and `KPS_MAIL_SEND_ENABLED` must be active. Outside production, only eligible addresses in `KPS_MAIL_TEST_RECIPIENTS` can receive alerts. The mail history identifies these as **Cảnh báo theo dõi Facebook**. The same incident cannot create another message for the same Admin. The worker checks the incident, binding and recipient again before delivery. A recovered or replaced incident cancels outstanding mail. A delivery failure does not repeat the Page sync.

After deployment, check the affected Page in **Phân tích MXH**. Existing rate-limit pauses can recover on the first eligible check. The worker spaces automatic Page starts and allows at most two recovery cycles per incident, first after six hours and then twelve hours after another limit. Times depend on worker availability. An exhausted Page needs manual review. On success, verify the next check, the actual sample time and the preserved earlier samples. Leave individually stopped posts stopped.

## When a post is skipped

For provider errors the client only isolates the explicit object-unavailable response (HTTP 400/404, Meta code 100 / subcode 33) on required reactions/comments calls. Because that response is ambiguous, it also probes Page discovery and the **same metric edge on another current post**. For a confirmed empty catalogue the worker can skip the post for this cycle only. It checks up to two eligible peers from the first five candidates. A nonempty response with no verifiable peer, a malformed catalogue or a Page-wide permission failure stops the run.

Token/authentication, explicit permission, rate-limit, transient/server, and unknown failures stop the run using the existing reconnect/backoff behavior. Missing optional views leave the real LIKE/comment values usable. Responses without any numeric metric skip that observation and cannot clear an existing failure streak.

The first verified isolated failure is retried on the next eligible run. Two distinct failed runs defer that post for one day. Further verified failures after retry extend its delay to two, four and then seven days. A successful sample clears the streak. A retry timestamp is the earliest permitted attempt. Actual observation depends on the worker, sampling window and job schedule.

A confirmed stop excludes the post from manual Page sync, automatic cadence and milestones, report-linked metric retrieval, and overdue alerts. Prior samples remain available for analysis. KPS does not create zero observations during a gap. When an assignee resumes tracking, the post becomes eligible under the usual sampling rules.

If the run stops on an unclassified response, use its provider diagnostics to determine the actual cause before expanding the skip rules. Do not replace a Page token solely because a post is unavailable.
