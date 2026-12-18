# CI and staging promotion

CI keeps the existing check names: **Frontend**, **Frontend checks**,
**Frontend browser tests**, **Backend**, **Backend container build**, and
**Branch policy**. This workflow does not change branch protection, deployments,
application behavior, mail schedules or AI budgets.

## Execution policy

| Event                                                                                                           | Frontend                                                                     | Backend / container                                                                              |
| --------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| Every PR into staging, including documentation and hotfixes                                                     | Node tests, ESLint, TypeScript, build, complete browser suite in four shards | Full tests and container validation                                                              |
| Every push to staging                                                                                           | Same complete checks                                                         | Full tests and container validation                                                              |
| Main PR from staging or merged main push, with verified successful full staging evidence and identical contents | Reuse the tested staging build; critical browser smoke in one shard          | Authentication, authorization, health and AI-budget smoke; reuse successful container validation |
| Main integration with conflicts, changed contents, extra changes, or missing/invalid evidence                   | Complete checks                                                              | Full tests and container validation                                                              |
| Direct/forced push, another main PR source, or manual Run workflow                                              | Complete checks                                                              | Full tests and container validation                                                              |

There is no targeted or checkbox/label hotfix shortcut. Staging always receives
full coverage. The complete isolated browser registry is
`tools/ci/browser-suites.mjs`; all registered files run across four Chromium
shards with one worker each. CI rejects focused `test.only` cases. Mocked browser
APIs and the fake backend AI driver do not call an AI provider or send real mail.

## When main can reuse staging

The verifier requires a same-repository `staging -> main` PR or its exact
associated merged push. It reconstructs the merge from its actual base and
source commits and requires a clean merge whose tree equals both the checked-out
integration and the staging source tree. A conflict resolution or an additional
main change causes full CI even when the PR source is named staging. A branch
name, merge message, checkbox or earlier green check is never sufficient.

Evidence must come from a completed, successful full CI run on that exact staging
commit. A completed full PR run into staging can also prove the same integrated
contents, so promotion does not have to wait for a duplicate staging push run.
The verifier binds that PR to the actual staging merge, reconstructs its tree,
and validates the recorded commit, tree and parents independently. A newer
failed staging run prevents reuse of older success.

The source run must have all successful foreground gates, all four actual browser
shards, full backend/container coverage, a full `ci-test-plan`, and an unexpired
`ci-frontend-build`. The push run may skip Branch policy; source PR evidence must
pass it. Missing permissions, API/network failures, incomplete or expired
artifacts, an unknown topology or a non-full source plan fall back to complete
CI. Old runs without the required evidence cannot authorize smoke.

The verifier has read permissions for contents, PRs and Actions. It uses only
metadata and artifact downloads; it does not execute artifact contents. API
credentials are not forwarded to signed artifact download URLs.

## Shared build and diagnostics

In full mode, **Frontend checks** runs Node tests, lint, TypeScript and Vite once.
The build enables existing UI preview flags and a relative API base for mocked
tests. Browser shards download this run's `ci-frontend-build` and serve it through
Vite preview. This build is a test artifact, not a production deployment.

In verified main smoke mode, **Frontend checks** downloads the build from the
specific proven staging run and republishes it for this run's browser smoke. It
does not repeat the complete Node/lint/build pipeline. If that artifact becomes
unavailable after planning, the job fails visibly; it cannot pass by testing an
empty or unrelated build. The remaining backend smoke still tests the current
checkout. Docker is rebuilt only in full mode because verified smoke has exactly
the contents whose container already passed on staging.

Plans and builds are retained for seven days. A promotion after expiration uses
full CI. Job summaries record mode, reason, source run and shard duration. Failed
browser shards retain screenshots, traces and JSON reports for seven days.
Frontend aggregates reject failed, cancelled or skipped prerequisites. There are
no automatic test retries that hide failed assertions.

## Local checks

```sh
node --test tests/ci-*.test.mjs
node node_modules/@playwright/test/cli.js test --config playwright.report-validation.config.ts --list
```

Planner and verifier tests cover complete staging coverage, exact promotion,
conflicts, extra changes, failed/newer runs, malformed evidence and missing
artifacts without production credentials. To exercise the shared-build browser
path, build with `VITE_API_BASE_URL=/`, `VITE_SPA_UI_PREVIEW_ENABLED=true` and
`VITE_WEBSITE_LEADS_ENABLED=true`, then set `CI_BROWSER_PREBUILT=true`. The normal
local Playwright command continues to support Vite dev. Manual **Run workflow**
always requests complete CI.

Elapsed time depends on runner availability, dependency caches and the slowest
required job. Compare the recorded full and main-smoke job durations before
claiming a measured reduction. Deployment validation remains separate from CI.
