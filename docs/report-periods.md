# Report period tabs

AI Insights and My Report Summary offer Day, Week and Month tabs. The month picker defaults to the previous calendar month, supports a custom inclusive range of 1–31 days in one popup with a single calendar on desktop and mobile, and highlights the selected interval in the KPS brown palette. Applying a range reads a preview; only an explicit generation action may enqueue AI. Monthly generation includes a scope/cost confirmation. Visible previous/next buttons and month/year selectors let users navigate to older months within the permitted history window (365 days by default). Browsing months retains an unfinished range and does not send an API request; Apply reads the chosen dates.

## Access

- AI report routes require an active KPS membership, OWNER/ADMIN/EXECUTIVE_ASSISTANT, and both existing ai.insights.view and reports.view permissions. Adding an AI permission to staff, HR or department-manager roles does not bypass the role boundary. Current data-scope restrictions still apply to approved manager roles.
- My Report Summary requires reports.view. Its GET endpoints always project the authenticated user's own authorized sources and employee units from a company run. User/employee selectors are rejected; company identifiers and budget fields are not returned. Reads, polling and exports do not generate AI or mail.
- Existing Word export role restrictions remain in force.

## API and compatibility

- `/api/ai/work-report-analyses`: existing end_date + days=1/7/30 requests remain supported. Explicit start_date + end_date permits 1–31 inclusive days; an optional days value must agree. Invalid/future/out-of-history ranges are rejected.
- `/api/reports/my-summary`, `/periods`, `/word`: read-only personal routes. Reads/exports require start_date and end_date. Exports additionally pin the displayed export_version.
- `/reports/my-summary` is the renamed personal entry. The old `/reports/my-weekly-summary` page, weekly API and mail links remain usable. Weekly automation/mail selection continues to default to 7 days.
- Calendar and custom ranges use the actual boundaries, including leap February and year changes. Matching source/period/settings reuse the existing run. No AI contract/model, scheduler, monthly budget cap, or automatic regeneration policy is changed.

## Release

No migration, seed, additional package or production SQL is required. Existing AI configuration, queues and monthly budget guards are reused. Month/custom reports are explicitly requested by a manager; this change does not enable a new automatic monthly mail cycle or historical backfill.

## Validation

Feature tests cover exact source boundaries, 31-day limits, leap years, reuse, authenticated personal projections, denied role overrides, GET-only reads and old weekly behavior. Browser coverage checks both screens, brown A–B selection, reverse selection, cancellation, mobile layout and no generation on period changes.
