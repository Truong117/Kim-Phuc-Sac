# CI and merge feedback

CI keeps the existing required check names: **Frontend**, **Frontend checks**,
**Frontend browser tests**, **Backend**, **Backend container build**, and the PR
branch policy. No branch protection, deployment or application behavior is changed.

## Execution modes

| Change / event                                                      | Browser gate                                                                           | Backend / container                                                           |
| ------------------------------------------------------------------- | -------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------- |
| Recognized feature PR into staging                                  | Affected suites plus critical smoke; one or two shards                                 | Full backend tests; image validation when backend application/runtime changes |
| Documentation-only PR into staging                                  | Critical smoke                                                                         | Full backend tests; unchanged image is not rebuilt                            |
| PR into main                                                        | Full browser regression, four shards                                                   | Full backend tests and image validation                                       |
| Explicit eligible hotfix PR                                         | Affected suites plus critical smoke; full regression starts after foreground gates     | Full backend tests; image validation when applicable                          |
| Verified already-tested merge push                                  | Critical browser smoke and backend authentication/authorization/health/AI-budget smoke | Image validation if backend application/runtime changed                       |
| Unknown paths, shared infrastructure, access or AI spending changes | Full browser regression, four shards                                                   | Full backend tests and image validation                                       |
| Unverified/direct/forced push or manual Run workflow                | Full regression                                                                        | Full backend tests and image validation                                       |

The complete isolated suite is registered once in
`tools/ci/browser-suites.mjs`: 27 files / 303 cases at this revision. Each CI shard
uses one Chromium worker. `fullyParallel` balances independent tests across four
shards (75–76 cases each at this revision); the other E2E configuration that uses a
real local backend is unchanged. All isolated APIs are mocked. These jobs do not
call an AI provider or send real mail.

## Shared build and diagnostics

`Frontend checks` runs Node tests, ESLint, TypeScript and the Vite build once.
The build uses the existing UI preview flag and relative API base for mocked
tests. Its run-scoped `ci-frontend-build` artifact is downloaded by every browser
shard; they serve it with Vite preview rather than recompiling through Vite dev.
The test artifact is not a production deployment.

The planner publishes the exact file selection and checkout evidence in
`ci-test-plan`. Job summaries show the mode, reason, shard count and browser
duration. Each failing shard uploads its own screenshots, trace and JSON report
for seven days. Plans/build artifacts live for two days. There are no automatic
test retries; a genuine failed assertion remains a failed check.

Frontend aggregates explicitly reject failed, cancelled or skipped prerequisites.
Unknown paths and incomplete diffs retain full coverage rather than selecting
zero tests. A shared translation, router, UI primitive, report component, AI
mutation client, access rule, budget/lease/retry guard or dependency change cannot
take the hotfix shortcut. Renames/deletions also use full coverage.

## Opt in to a small hotfix

Keep the existing branch flow: `hotfix/* -> staging -> main`. In the PR
description, add this exact standalone line:

```markdown
- [x] CI hotfix
```

An existing `ci:hotfix` label is an equivalent opt-in; creating a repository label
is not required. The marker is available for same-repository `hotfix/* -> staging`
and `staging -> main` PRs only. A patch must have at most 12 paths and 400 added
plus removed lines, no binary/deleted/renamed files, and complete recognized
coverage. Access, AI spending, shared infrastructure and unmapped changes always
retain full CI even with the marker. Unchecking the box/removing the label reruns
the normal policy. Adding a marker to an ineligible PR never bypasses a gate.

Once required foreground checks pass, `Hotfix extended regression` runs all tests
in four background shards. It is deliberately outside the required `Frontend`
aggregate so that existing required checks can finish first. Its failures remain
visible and must be investigated/fixed or the hotfix reverted. Do not add the
extended jobs as required checks if the faster hotfix lane is desired; the
existing stable required checks continue to validate the foreground gate.

The checkbox must be a standalone rendered list item. Markers inside HTML
comments, fenced or indented code examples, and raw HTML code blocks do not opt
into the hotfix lane.

## Avoid duplicate full runs after merge

The push verifier requires an exact associated merged PR, the same source and
target repository, all successful foreground checks, and immutable checkout
evidence from that run's plan artifact. It compares the tested base/source
parents and tree to a locally reconstructed merge and the pushed tree. A merge
message alone is not evidence. Conflicts, an advanced baseline, missing/expired
artifacts, missing API permission, network errors or unknown results all fall
back to full CI. Old pre-optimization runs have no evidence artifact and cannot
authorize the fast path.

The verifier uses only read permissions for contents, PRs and Actions. It neither
changes repository settings nor grants a deployment permission. Composer
downloads and Docker layers are cached; a backend application change still
builds and tests the image even when its browser selection is targeted.

## Local checks

```sh
node --test tests/ci-*.test.mjs
node node_modules/@playwright/test/cli.js test --config playwright.report-validation.config.ts --list
node node_modules/@playwright/test/cli.js test --config playwright.report-validation.config.ts --shard=1/4
```

The default local browser command uses Vite dev and enables the website-leads
preview flag alongside the SPA preview flag so the shared registry is runnable.
To exercise the shared-build
path, build with `VITE_API_BASE_URL=/` and
`VITE_SPA_UI_PREVIEW_ENABLED=true` and `VITE_WEBSITE_LEADS_ENABLED=true`, then set `CI_BROWSER_PREBUILT=true` for the
browser command. No production credentials are required. `Run workflow` always
requests the full suite when a manual complete regression is needed.

Elapsed time depends on runner availability and the slowest required job. Compare
the new per-shard job summaries with previous runs before claiming a measured
percentage improvement; the initial 3–5 minute hotfix estimate remains a target.
