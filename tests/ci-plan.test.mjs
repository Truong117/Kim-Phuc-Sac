import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import {
  existsSync,
  mkdtempSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import test from "node:test";
import {
  browserSpecs,
  criticalSmokeSpec,
} from "../tools/ci/browser-suites.mjs";
import {
  hasHotfixCheckbox,
  inputFromEvent,
  parseNameStatus,
  parseNumstat,
  planCi,
} from "../tools/ci/plan.mjs";

const repo = fileURLToPath(new URL("..", import.meta.url));
const planner = fileURLToPath(new URL("../tools/ci/plan.mjs", import.meta.url));
const pr = (overrides = {}) => ({
  eventName: "pull_request",
  baseRef: "staging",
  headRef: "feature/spa",
  sameRepo: true,
  labels: [],
  files: ["src/features/spa/presentation.ts"],
  ...overrides,
});
const hotfix = (overrides = {}) =>
  pr({
    headRef: "hotfix/spa-display",
    labels: ["ci:hotfix"],
    changedLines: 40,
    hasBinaryChanges: false,
    ...overrides,
  });

test("registry covers every isolated UI spec once, and each selected file exists", () => {
  const isolated = readdirSync(path.join(repo, "e2e"))
    .filter((file) => file.endsWith("-ui.spec.ts"))
    .sort();
  assert.equal(browserSpecs.length, 27);
  assert.equal(new Set(browserSpecs).size, browserSpecs.length);
  assert.deepEqual([...browserSpecs].sort(), isolated);
  assert.ok(Object.isFrozen(browserSpecs));
  assert.ok(browserSpecs.includes(criticalSmokeSpec));
  for (const input of [
    pr(),
    hotfix(),
    pr({ baseRef: "main" }),
    { eventName: "workflow_dispatch" },
    pr({ eventName: "push", headRef: "staging", verifiedMerge: true }),
    pr({ files: ["docs/contributing.md"] }),
  ]) {
    const plan = planCi(input);
    assert.ok(plan.files.length > 0);
    assert.ok(plan.files.includes(criticalSmokeSpec));
    assert.equal(plan.total_shards, plan.shards.length);
    for (const spec of plan.files)
      assert.ok(existsSync(path.join(repo, "e2e", spec)), spec);
  }
});

test("staging feature changes select their suites and critical smoke", () => {
  const plan = planCi(pr());
  assert.equal(plan.mode, "targeted");
  assert.deepEqual(plan.files, ["spa-ui.spec.ts", criticalSmokeSpec]);
  assert.deepEqual(plan.shards, [1]);
  assert.equal(plan.container_required, false);
  assert.equal(plan.backend_smoke, false);
  assert.equal(plan.background_full, false);
  const combined = planCi(
    pr({
      files: ["src/features/spa/presentation.ts", "src/services/crmService.ts"],
    }),
  );
  assert.deepEqual(combined.shards, [1, 2]);
  assert.ok(combined.files.includes("crm-ui.spec.ts"));
  assert.ok(combined.files.includes("report-validation-ui.spec.ts"));
});

test("the same recognized backend feature includes browser contract coverage", () => {
  for (const file of [
    "backend/app/Http/Controllers/Spa/SpaBookingController.php",
    "backend/app/Services/Spa/SpaCatalogService.php",
    "backend/tests/Feature/SpaBookingTest.php",
  ]) {
    const plan = planCi(pr({ files: [file] }));
    assert.equal(plan.mode, "targeted", file);
    assert.ok(plan.files.includes("spa-ui.spec.ts"), file);
    assert.equal(
      plan.container_required,
      file.startsWith("backend/app/"),
      file,
    );
  }
  assert.equal(
    planCi(pr({ files: ["backend/app/Services/UnmappedService.php"] })).mode,
    "full",
  );
});

test("shared reporting consumers and paid AI entrypoints always retain full coverage", () => {
  for (const file of [
    "src/utils/reportPresentation.ts",
    "src/components/reports/WeeklyWordExport.tsx",
    "src/components/reports/ReportPeriodPicker.tsx",
    "src/utils/reportPeriod.ts",
    "src/utils/reportSales.ts",
    "src/types/reports.ts",
    "src/types/reportedSales.ts",
    "src/types/workReportAnalysis.ts",
    "src/types/personalWeeklyReport.ts",
    "src/hooks/useWorkReportDraft.ts",
    "src/hooks/useWorkReportAnalysis.ts",
    "src/utils/analysisRegeneration.ts",
    "src/utils/workAnalysisRoute.ts",
    "src/services/workReportAnalysisService.ts",
    "src/services/dailyDocumentService.ts",
    "src/hooks/useDailyDocuments.ts",
    "src/types/dailyDocument.ts",
    "src/pages/AI/WorkReportInsights.tsx",
    "src/pages/AI/DailyDocuments.tsx",
    "src/components/ai/WorkAnalysisResult.tsx",
    "src/components/ai/DailyDocumentResult.tsx",
    "src/services/aiDailyReportService.ts",
    "backend/app/Services/ReportScopeService.php",
    "backend/app/Http/Controllers/AI/DailyDocumentController.php",
    "backend/app/Http/Controllers/AI/WorkReportAnalysisController.php",
    "backend/app/Models/WorkReportAnalysis.php",
  ]) {
    assert.ok(existsSync(path.join(repo, file)), file);
    for (const input of [
      pr({ files: [file] }),
      hotfix({ files: [file] }),
      pr({
        eventName: "push",
        headRef: "staging",
        verifiedMerge: true,
        files: [file],
      }),
    ]) {
      const plan = planCi(input);
      assert.equal(plan.mode, "full", file);
      assert.deepEqual(plan.files, browserSpecs, file);
      assert.equal(plan.background_full, false, file);
    }
  }
});

test("report pages and domain services include every related reader, while unknown report names fail closed", () => {
  for (const file of [
    "src/pages/Reports/ReportHistory.tsx",
    "src/services/reportService.ts",
    "backend/app/Services/WorkReportService.php",
  ]) {
    const plan = planCi(pr({ files: [file] }));
    assert.equal(plan.mode, "targeted", file);
    for (const spec of [
      "weekly-ai-reader-ui.spec.ts",
      "daily-document-reader-ui.spec.ts",
      "dashboard-weekly-reporting-ui.spec.ts",
      "mail-compose-ui.spec.ts",
      criticalSmokeSpec,
    ])
      assert.ok(plan.files.includes(spec), `${file}: ${spec}`);
  }
  for (const file of [
    "src/services/reportUnknownService.ts",
    "backend/app/Services/ReportUnknownService.php",
    "src/utils/unmappedFormatting.ts",
  ]) {
    assert.equal(planCi(hotfix({ files: [file] })).mode, "full", file);
  }
});

test("mail credentials, social token handling and paid AI retain the full gate before domain selection", () => {
  for (const file of [
    "backend/app/Services/Mail/MailConnectionService.php",
    "backend/app/Services/Mail/Gmail/GmailConfiguration.php",
    "backend/app/Services/Mail/Gmail/GmailApiTransport.php",
    "backend/app/Services/Mail/Gmail/GmailOAuthProvider.php",
    "backend/app/Services/Mail/Gmail/GmailTokenStore.php",
    "backend/app/Services/Mail/MailOutbox.php",
    "backend/app/Services/Integrations/IntegrationUrl.php",
    "backend/app/Services/Social/FacebookApiException.php",
    "backend/app/Services/Social/FacebookMetricsClient.php",
    "backend/app/Services/Social/FacebookPostSampler.php",
    "backend/app/Services/Social/SocialMetricsSync.php",
    "backend/app/Services/Social/Analytics/FacebookAnalyticsAi.php",
    "backend/app/Services/Social/Analytics/FacebookAnalyticsSync.php",
    "backend/app/Http/Controllers/Integrations/MailController.php",
    "backend/app/Http/Controllers/Integrations/IntegrationController.php",
    "backend/app/Http/Controllers/Integrations/SocialMetricsController.php",
    "backend/app/Http/Controllers/Integrations/FacebookAnalyticsController.php",
    "backend/app/Http/Requests/Integrations/SaveIntegrationRequest.php",
    "backend/app/Models/MailConnection.php",
    "backend/app/Models/MailMessage.php",
    "backend/app/Models/SocialConnection.php",
    "backend/app/Models/IntegrationEntry.php",
    "backend/app/Models/FacebookAnalyticsAnalysis.php",
    "backend/app/Jobs/AnalyzeFacebookAnalytics.php",
    "src/services/mailService.ts",
    "src/services/integrationService.ts",
    "src/services/facebookAnalyticsService.ts",
    "src/components/mail/MailWorkspace.tsx",
    "src/components/integrations/SocialConnectionForm.tsx",
    "src/components/integrations/SocialMetricsPanel.tsx",
    "src/components/integrations/IntegrationDialog.tsx",
    "src/components/integrations/model.ts",
    "src/components/social-analytics/AnalyticsAiPanel.tsx",
    "src/pages/SocialAnalytics/FacebookAnalytics.tsx",
  ]) {
    assert.ok(existsSync(path.join(repo, file)), file);
    for (const input of [
      pr({ files: [file] }),
      hotfix({ files: [file] }),
      hotfix({ baseRef: "main", headRef: "staging", files: [file] }),
      pr({
        eventName: "push",
        headRef: "staging",
        verifiedMerge: true,
        files: [file],
      }),
    ]) {
      const plan = planCi(input);
      assert.equal(plan.mode, "full", file);
      assert.deepEqual(plan.files, browserSpecs, file);
      assert.deepEqual(plan.shards, [1, 2, 3, 4], file);
      assert.equal(plan.container_required, true, file);
      assert.equal(plan.background_full, false, file);
    }
  }
  // New implementations in these security-owning namespaces also fail closed.
  for (const file of [
    "backend/app/Services/Mail/NewDeliveryClient.php",
    "backend/app/Services/Social/NewExternalClient.php",
    "backend/app/Services/Integrations/NewConnection.php",
    "backend/app/Http/Controllers/Integrations/NewConnectionController.php",
    "backend/app/Http/Requests/Integrations/NewConnectionRequest.php",
  ])
    assert.equal(planCi(hotfix({ files: [file] })).mode, "full", file);
});

test("neighboring mail, integration and analytics presentation stays targeted", () => {
  for (const file of [
    "backend/app/Services/Mail/MailPresentation.php",
    "src/components/mail/MailBodyPreview.tsx",
    "src/components/mail/MailHistory.tsx",
    "src/components/integrations/IntegrationTable.tsx",
    "src/components/social-analytics/FacebookTrackingIssues.tsx",
  ]) {
    assert.ok(existsSync(path.join(repo, file)), file);
    const plan = planCi(hotfix({ files: [file] }));
    assert.equal(plan.mode, "hotfix", file);
    assert.ok(plan.files.includes(criticalSmokeSpec), file);
    assert.ok(plan.files.length < browserSpecs.length, file);
    assert.equal(plan.background_full, true, file);
  }
});

test("mapped backend runtime changes keep container validation in targeted, hotfix and postmerge plans", () => {
  const file = "backend/app/Services/Spa/SpaCatalogService.php";
  for (const input of [
    pr({ files: [file] }),
    hotfix({ files: [file] }),
    pr({
      eventName: "push",
      headRef: "staging",
      verifiedMerge: true,
      files: [file],
    }),
  ]) {
    assert.equal(planCi(input).container_required, true);
  }
  assert.equal(
    planCi(pr({ files: ["backend/tests/Feature/SpaBookingTest.php"] }))
      .container_required,
    false,
  );
  for (const file of [
    "backend/public/index.php",
    "backend/resources/views/app.blade.php",
  ])
    assert.equal(planCi(pr({ files: [file] })).container_required, true);
});

test("main PR and manual runs retain all suites and four shards", () => {
  for (const input of [
    pr({ baseRef: "main", headRef: "staging" }),
    pr({ baseRef: "main", headRef: "hotfix/display" }),
    { eventName: "workflow_dispatch" },
  ]) {
    const plan = planCi(input);
    assert.equal(plan.mode, "full");
    assert.deepEqual(plan.files, browserSpecs);
    assert.deepEqual(plan.shards, [1, 2, 3, 4]);
    assert.equal(plan.container_required, true);
  }
});

test("hotfix label is bounded by same-repository route, patch size and binary evidence", () => {
  for (const input of [
    hotfix(),
    hotfix({ baseRef: "main", headRef: "staging" }),
  ]) {
    const plan = planCi(input);
    assert.equal(plan.mode, "hotfix");
    assert.equal(plan.background_full, true);
    assert.deepEqual(plan.files, ["spa-ui.spec.ts", criticalSmokeSpec]);
  }
  for (const options of [
    { sameRepo: false },
    { headRef: "feature/spa" },
    { changedLines: undefined },
    { changedLines: 401 },
    { changedLines: -1 },
    { changedLines: 1.5 },
    { hasBinaryChanges: true },
    { hasBinaryChanges: undefined },
    {
      files: Array.from(
        { length: 13 },
        (_, i) => `src/features/spa/display${i}.ts`,
      ),
    },
  ]) {
    const plan = planCi(hotfix(options));
    assert.equal(plan.mode, "targeted", JSON.stringify(options));
    assert.equal(plan.background_full, false);
  }
  assert.equal(
    planCi(hotfix({ baseRef: "main", headRef: "hotfix/spa" })).mode,
    "full",
  );
  assert.equal(planCi(hotfix({ changedLines: 400 })).mode, "hotfix");
  assert.equal(
    planCi(
      hotfix({
        files: Array.from(
          { length: 12 },
          (_, i) => `src/features/spa/display${i}.ts`,
        ),
      }),
    ).mode,
    "hotfix",
  );
});

test("high-risk and shared changes cannot use the hotfix escape hatch", () => {
  const paths = [
    "src/services/authService.ts",
    "src/types/authorization.ts",
    "backend/app/Services/KpsMembershipResolver.php",
    "backend/app/Models/Permission.php",
    "backend/app/Services/AI/AiGateway.php",
    "backend/app/Services/AI/ReportGenerator.php",
    "src/utils/aiWallet.ts",
    "backend/app/Models/AiBudgetPeriod.php",
    "backend/app/Services/LeaseStore.php",
    "backend/app/Services/RetrySpendingGuard.php",
    "src/services/aiCostService.ts",
    "src/App.tsx",
    "src/main.tsx",
    "src/layout/AppLayout.tsx",
    "src/locales/en/common.json",
    "src/i18n/index.ts",
    "src/components/ui/button/Button.tsx",
    "src/components/form/Label.tsx",
    "src/services/apiClient.ts",
    "src/hooks/useModal.ts",
    "src/index.css",
    "src/icons/index.ts",
    "package-lock.json",
    "backend/composer.json",
    "backend/Dockerfile",
    "backend/config/queue.php",
    "backend/routes/api.php",
    "backend/database/migrations/new_table.php",
    ".github/workflows/ci.yml",
    "tools/ci/plan.mjs",
    "deployment/vercel-config.mjs",
    "vite.config.ts",
    "AGENTS.md",
    "backend/app/Policies/ReportPolicy.php",
    "docs/security.md",
  ];
  for (const file of paths) {
    for (const input of [
      hotfix({ files: [file] }),
      pr({
        eventName: "push",
        headRef: "staging",
        verifiedMerge: true,
        files: [file],
      }),
    ]) {
      const plan = planCi(input);
      assert.equal(plan.mode, "full", file);
      assert.equal(plan.background_full, false, file);
    }
  }
});

test("unknown paths and malformed events fail closed with no empty selection", () => {
  for (const input of [
    null,
    {},
    pr({ files: [] }),
    pr({ files: undefined }),
    pr({ eventName: "pull_request_target" }),
    pr({ baseRef: "other" }),
    pr({ sameRepo: undefined }),
    pr({ labels: [{ name: "ci:hotfix" }] }),
    pr({ files: ["../src/features/spa/presentation.ts"] }),
    pr({ files: ["C:/outside.ts"] }),
    pr({ files: ["src/features/spa/\u0000file.ts"] }),
    pr({ files: ["src/new-feature.ts"] }),
    hotfix({ files: ["backend/app/Services/Unknown.php"] }),
    pr({ files: ["src/pages/WeeklyPlans/WeeklyPlanList.tsx"] }),
    pr({ files: ["e2e/auth.spec.ts"] }),
    pr({ files: ["e2e/weekly-planning-v3.spec.ts"] }),
    pr({ files: ["e2e/new-suite.spec.ts"] }),
    pr({ files: ["e2e/helpers.ts"] }),
    pr({ files: ["src/features/spa/presentation.ts", "unknown/file.ts"] }),
  ]) {
    const plan = planCi(input);
    assert.equal(plan.mode, "full", JSON.stringify(input));
    assert.deepEqual(plan.files, browserSpecs);
  }
});

test("isolated E2E changes select the exact registered spec, plus smoke", () => {
  for (const spec of browserSpecs) {
    // Security-sensitive specs still require full regression.
    const plan = planCi(pr({ files: [`e2e/${spec}`] }));
    if (/cost/.test(spec)) assert.equal(plan.mode, "full");
    else
      assert.deepEqual(
        plan.files,
        browserSpecs.filter(
          (file) => file === spec || file === criticalSmokeSpec,
        ),
      );
  }
});

test("documentation and path normalization preserve a minimal nonempty gate", () => {
  assert.deepEqual(
    planCi(pr({ files: ["docs/contributing.md", "README.md"] })).files,
    [criticalSmokeSpec],
  );
  const input = pr({
    files: [
      ".\\src\\features\\spa\\presentation.ts",
      "src/features/spa/presentation.ts",
    ],
  });
  const original = structuredClone(input);
  assert.deepEqual(planCi(input).files, ["spa-ui.spec.ts", criticalSmokeSpec]);
  assert.deepEqual(input, original, "pure planning must not mutate inputs");
});

test("only verified successful merged pushes can use postmerge smoke", () => {
  for (const branch of ["staging", "main"]) {
    for (const verifiedMerge of [undefined, false, "true"]) {
      assert.equal(
        planCi(
          pr({
            eventName: "push",
            baseRef: branch,
            headRef: branch,
            verifiedMerge,
          }),
        ).mode,
        "full",
      );
    }
    const plan = planCi(
      pr({
        eventName: "push",
        baseRef: branch,
        headRef: branch,
        verifiedMerge: true,
      }),
    );
    assert.equal(plan.mode, "postmerge-smoke");
    assert.deepEqual(plan.files, [criticalSmokeSpec]);
    assert.deepEqual(plan.shards, [1]);
    assert.equal(plan.backend_smoke, true);
    assert.equal(plan.container_required, false);
    assert.equal(plan.background_full, false);
  }
  assert.equal(
    planCi(
      pr({
        eventName: "push",
        baseRef: "main",
        headRef: "staging",
        verifiedMerge: true,
      }),
    ).mode,
    "full",
  );
});

test("NUL-delimited diff parsing retains both rename paths and deletions", () => {
  const changes = parseNameStatus(
    "M\0src/features/spa/display.ts\0R100\0src/services/authService.ts\0src/features/spa/renamed.ts\0D\0src/features/spa/old.ts\0",
  );
  assert.deepEqual(changes.files, [
    "src/features/spa/display.ts",
    "src/services/authService.ts",
    "src/features/spa/renamed.ts",
    "src/features/spa/old.ts",
  ]);
  assert.deepEqual(changes.deletedFiles, ["src/features/spa/old.ts"]);
  assert.deepEqual(changes.renamedFiles, [
    { from: "src/services/authService.ts", to: "src/features/spa/renamed.ts" },
  ]);
  assert.equal(planCi(hotfix(changes)).mode, "full");
  assert.equal(
    planCi(hotfix({ deletedFiles: ["src/features/spa/old.ts"] })).mode,
    "full",
  );
  assert.equal(
    planCi(
      hotfix({
        renamedFiles: [
          { from: "src/features/spa/a.ts", to: "src/features/spa/b.ts" },
        ],
      }),
    ).mode,
    "full",
  );
  for (const output of ["R100\0old\0", "D\0", "T\0file\0", "M\tquoted-name\0"])
    assert.throws(() => parseNameStatus(output));
  assert.deepEqual(
    parseNumstat("20\t10\tsrc/features/spa/space name.ts\0-\t-\timage.png\0"),
    { changedLines: 30, hasBinaryChanges: true },
  );
  assert.throws(() => parseNumstat("not valid\0"));
});

function fixture(t) {
  const cwd = mkdtempSync(path.join(os.tmpdir(), "kps-ci-plan-"));
  t.after(() => rmSync(cwd, { recursive: true, force: true }));
  const git = (...args) => {
    const run = spawnSync("git", args, { cwd, encoding: "utf8", shell: false });
    assert.equal(run.status, 0, run.stderr);
    return run.stdout.trim();
  };
  git("init", "--quiet");
  mkdirSync(path.join(cwd, "src/features/spa"), { recursive: true });
  const feature = path.join(cwd, "src/features/spa/presentation.ts");
  writeFileSync(feature, "export const label = 'before';\n");
  git("add", ".");
  const commit = () =>
    git(
      "-c",
      "user.name=CI Test",
      "-c",
      "user.email=ci@example.test",
      "-c",
      "commit.gpgsign=false",
      "commit",
      "--quiet",
      "-m",
      "fixture",
    );
  commit();
  const before = git("rev-parse", "HEAD");
  writeFileSync(feature, "export const label = 'after';\n");
  git("add", ".");
  commit();
  const after = git("rev-parse", "HEAD");
  const tree = git("rev-parse", "HEAD^{tree}");
  mkdirSync(path.join(cwd, "e2e"));
  for (const spec of browserSpecs)
    writeFileSync(path.join(cwd, "e2e", spec), "");
  return { cwd, before, after, tree };
}

test("CLI derives verified push diffs and emits the exact workflow contract", (t) => {
  const { cwd, before, after, tree } = fixture(t);
  const eventPath = path.join(cwd, "event.json");
  const outputPath = path.join(cwd, "output.txt");
  const summaryPath = path.join(cwd, "summary.md");
  writeFileSync(
    eventPath,
    JSON.stringify({ ref: "refs/heads/staging", before, after }),
  );
  const env = {
    ...process.env,
    GITHUB_EVENT_NAME: "push",
    GITHUB_EVENT_PATH: eventPath,
    GITHUB_SHA: after,
    GITHUB_OUTPUT: outputPath,
    GITHUB_STEP_SUMMARY: summaryPath,
    CI_VERIFIED_MERGE: "true",
    GITHUB_REPOSITORY: "kps/internal",
  };
  const run = spawnSync(process.execPath, [planner], {
    cwd,
    env,
    encoding: "utf8",
    shell: false,
  });
  assert.equal(run.status, 0, run.stderr);
  const plan = JSON.parse(
    readFileSync(path.join(cwd, ".ci/plan.json"), "utf8"),
  );
  assert.equal(plan.mode, "postmerge-smoke");
  assert.deepEqual(plan.evidence, {
    event_name: "push",
    repository: "kps/internal",
    pr_number: null,
    base_sha: before,
    head_sha: after,
    tested_commit: after,
    tested_tree: tree,
    parents: [before],
  });
  const outputs = Object.fromEntries(
    readFileSync(outputPath, "utf8")
      .trim()
      .split(/\r?\n/)
      .map((line) => [
        line.slice(0, line.indexOf("=")),
        line.slice(line.indexOf("=") + 1),
      ]),
  );
  assert.deepEqual(Object.keys(outputs), [
    "mode",
    "reason",
    "matrix",
    "total_shards",
    "background_full",
    "container_required",
    "backend_smoke",
  ]);
  assert.deepEqual(JSON.parse(outputs.matrix), { shard: [1] });
  assert.equal(outputs.backend_smoke, "true");
  assert.match(readFileSync(summaryPath, "utf8"), /postmerge-smoke/);
  assert.match(run.stdout, /CI plan: postmerge-smoke/);
  const input = inputFromEvent(
    { ref: "refs/heads/staging", before, after },
    env,
    cwd,
  );
  assert.equal(input.changedLines, 2);
  assert.equal(input.hasBinaryChanges, false);
  assert.deepEqual(input.files, ["src/features/spa/presentation.ts"]);
});

test("CLI never turns malformed events, zero-before pushes or missing git evidence into skips", (t) => {
  const { cwd, before, after } = fixture(t);
  const eventPath = path.join(cwd, "event.json");
  const env = {
    ...process.env,
    GITHUB_EVENT_NAME: "push",
    GITHUB_EVENT_PATH: eventPath,
    GITHUB_SHA: after,
    GITHUB_OUTPUT: "",
    GITHUB_STEP_SUMMARY: "",
    CI_VERIFIED_MERGE: "true",
  };
  for (const event of [
    null,
    {},
    { ref: "refs/heads/main", before: "0".repeat(40), after },
    { ref: "refs/heads/staging", before: "a".repeat(40), after },
    { ref: "refs/heads/staging", before, after: "$(echo unsafe)" },
  ]) {
    writeFileSync(eventPath, JSON.stringify(event));
    const run = spawnSync(process.execPath, [planner], {
      cwd,
      env,
      encoding: "utf8",
      shell: false,
    });
    assert.equal(run.status, 0, run.stderr);
    const plan = JSON.parse(
      readFileSync(path.join(cwd, ".ci/plan.json"), "utf8"),
    );
    assert.equal(plan.mode, "full", JSON.stringify(event));
    assert.deepEqual(plan.files, browserSpecs);
    assert.equal(plan.container_required, true);
  }
  writeFileSync(eventPath, "{bad json");
  const malformed = spawnSync(process.execPath, [planner], {
    cwd,
    env,
    encoding: "utf8",
    shell: false,
  });
  assert.equal(malformed.status, 0);
  assert.equal(
    JSON.parse(readFileSync(path.join(cwd, ".ci/plan.json"), "utf8")).mode,
    "full",
  );
});

test("PR event validation requires known base, head, merge and matching checkout", (t) => {
  const { cwd, before, after } = fixture(t);
  const event = {
    number: 42,
    pull_request: {
      base: {
        ref: "staging",
        sha: before,
        repo: { full_name: "kps/internal" },
      },
      head: {
        ref: "hotfix/spa",
        sha: after,
        repo: { full_name: "kps/internal" },
      },
      labels: [{ name: "ci:hotfix" }],
    },
  };
  const env = {
    GITHUB_EVENT_NAME: "pull_request",
    GITHUB_SHA: after,
    GITHUB_BASE_REF: "staging",
    GITHUB_HEAD_REF: "hotfix/spa",
  };
  assert.equal(planCi(inputFromEvent(event, env, cwd)).mode, "hotfix");
  const input = inputFromEvent(event, env, cwd);
  assert.deepEqual(input.evidence, {
    event_name: "pull_request",
    repository: "kps/internal",
    pr_number: 42,
    base_sha: before,
    head_sha: after,
    tested_commit: after,
    tested_tree: spawnSync("git", ["rev-parse", "HEAD^{tree}"], {
      cwd,
      encoding: "utf8",
    }).stdout.trim(),
    parents: [before],
  });
  assert.ok(Object.isFrozen(input.evidence));
  assert.ok(Object.isFrozen(input.evidence.parents));
  assert.throws(() =>
    inputFromEvent(event, { ...env, GITHUB_SHA: before }, cwd),
  );
  assert.throws(() =>
    inputFromEvent(event, { ...env, GITHUB_HEAD_REF: "different" }, cwd),
  );
  for (const key of ["base", "head"]) {
    const invalid = structuredClone(event);
    invalid.pull_request[key].sha = "a".repeat(40);
    assert.throws(() => inputFromEvent(invalid, env, cwd));
  }
});

test("CLI evidence preserves the original PR base and factual merge parents independently of commit messages", (t) => {
  const { cwd, before, after } = fixture(t);
  const git = (...args) => {
    const run = spawnSync("git", args, { cwd, encoding: "utf8", shell: false });
    assert.equal(run.status, 0, run.stderr);
    return run.stdout.trim();
  };
  git("checkout", "--quiet", "-b", "staging", before);
  writeFileSync(
    path.join(cwd, "README.md"),
    "Base branch advanced independently.\n",
  );
  git("add", "README.md");
  const identity = [
    "-c",
    "user.name=CI Test",
    "-c",
    "user.email=ci@example.test",
    "-c",
    "commit.gpgsign=false",
  ];
  git(...identity, "commit", "--quiet", "-m", "advance base");
  const originalBase = git("rev-parse", "HEAD");
  git(
    ...identity,
    "merge",
    "--quiet",
    "--no-ff",
    after,
    "-m",
    `Merge fixture\n\nparent ${"a".repeat(40)}\ntree ${"b".repeat(40)}`,
  );
  const merge = git("rev-parse", "HEAD");
  const tree = git("rev-parse", "HEAD^{tree}");
  const event = {
    number: 43,
    pull_request: {
      base: {
        ref: "staging",
        sha: originalBase,
        repo: { full_name: "kps/internal" },
      },
      head: {
        ref: "hotfix/spa",
        sha: after,
        repo: { full_name: "kps/internal" },
      },
      labels: [{ name: "ci:hotfix" }],
    },
  };
  const eventPath = path.join(cwd, "event.json");
  writeFileSync(eventPath, JSON.stringify(event));
  const env = {
    ...process.env,
    GITHUB_EVENT_NAME: "pull_request",
    GITHUB_EVENT_PATH: eventPath,
    GITHUB_SHA: merge,
    GITHUB_REPOSITORY: "kps/internal",
    GITHUB_BASE_REF: "staging",
    GITHUB_HEAD_REF: "hotfix/spa",
    GITHUB_OUTPUT: "",
    GITHUB_STEP_SUMMARY: "",
  };
  const run = spawnSync(process.execPath, [planner], {
    cwd,
    env,
    encoding: "utf8",
    shell: false,
  });
  assert.equal(run.status, 0, run.stderr);
  const plan = JSON.parse(
    readFileSync(path.join(cwd, ".ci/plan.json"), "utf8"),
  );
  assert.equal(plan.mode, "hotfix");
  assert.deepEqual(plan.evidence, {
    event_name: "pull_request",
    repository: "kps/internal",
    pr_number: 43,
    base_sha: originalBase,
    head_sha: after,
    tested_commit: merge,
    tested_tree: tree,
    parents: [originalBase, after],
  });
  assert.notEqual(originalBase, git("merge-base", originalBase, after));
});

test("CLI only treats an explicit checked hotfix marker as opt-in and never enables it for a fork", (t) => {
  const { cwd, before, after } = fixture(t);
  const eventPath = path.join(cwd, "event.json");
  const env = {
    ...process.env,
    GITHUB_EVENT_NAME: "pull_request",
    GITHUB_EVENT_PATH: eventPath,
    GITHUB_SHA: after,
    GITHUB_REPOSITORY: "kps/internal",
    GITHUB_BASE_REF: "staging",
    GITHUB_HEAD_REF: "hotfix/spa",
    GITHUB_OUTPUT: "",
    GITHUB_STEP_SUMMARY: "",
  };
  for (const { body, fork = false, expected } of [
    { body: "Change summary\n\n- [x] CI hotfix\n", expected: "hotfix" },
    { body: "   -  [X]\tCI hotfix \r\n", expected: "hotfix" },
    { body: "\t-  [X]\tCI hotfix \r\n", expected: "targeted" },
    { body: "    - [x] CI hotfix", expected: "targeted" },
    { body: "<!--\n- [x] CI hotfix\n-->", expected: "targeted" },
    { body: "<!-- hidden -->- [x] CI hotfix", expected: "targeted" },
    { body: "<pre>\n- [x] CI hotfix\n</pre>", expected: "targeted" },
    { body: "- [ ] CI hotfix", expected: "targeted" },
    {
      body: "Please enable - [x] CI hotfix for this change.",
      expected: "targeted",
    },
    { body: "- [x] CI hotfix extra text", expected: "targeted" },
    { body: "> - [x] CI hotfix", expected: "targeted" },
    { body: "```markdown\n- [x] CI hotfix\n```", expected: "targeted" },
    { body: "~~~markdown\n- [x] CI hotfix\n~~~~", expected: "targeted" },
    { body: "````markdown\n```\n- [x] CI hotfix\n````", expected: "targeted" },
    { body: "~~~\n```\n- [x] CI hotfix\n~~~", expected: "targeted" },
    {
      body: "```example\n- [x] CI hotfix\n````\n\n- [x] CI hotfix",
      expected: "hotfix",
    },
    { body: "- [x] CI hotfix", fork: true, expected: "targeted" },
  ]) {
    const event = {
      number: 44,
      pull_request: {
        body,
        labels: [],
        base: {
          ref: "staging",
          sha: before,
          repo: { full_name: "kps/internal" },
        },
        head: {
          ref: "hotfix/spa",
          sha: after,
          repo: { full_name: fork ? "external/fork" : "kps/internal" },
        },
      },
    };
    writeFileSync(eventPath, JSON.stringify(event));
    const run = spawnSync(process.execPath, [planner], {
      cwd,
      env,
      encoding: "utf8",
      shell: false,
    });
    assert.equal(run.status, 0, run.stderr);
    const plan = JSON.parse(
      readFileSync(path.join(cwd, ".ci/plan.json"), "utf8"),
    );
    assert.equal(plan.mode, expected, JSON.stringify({ body, fork }));
    assert.equal(plan.background_full, expected === "hotfix");
  }
});

test("hotfix Markdown scanner requires a matching fence and ignores unchecked, quoted and example markers", () => {
  for (const body of [
    undefined,
    null,
    "- [ ] CI hotfix",
    "> - [x] CI hotfix",
    "```\n- [x] CI hotfix",
    "~~~~markdown\n~~~\n- [x] CI hotfix\n~~~~",
    "```markdown\n~~~\n- [x] CI hotfix\n```",
    "```markdown\n- [x] CI hotfix\n```",
    "~~~md\n- [X] CI hotfix\n~~~",
    "<!--\n- [x] CI hotfix\n-->",
    "<!--\n```\n-->\n    - [x] CI hotfix",
    "<!-- hidden -->- [x] CI hotfix",
    "<!-- hidden\n--> - [x] CI hotfix",
    "<!-- one --> <!-- two\n- [x] CI hotfix\n-->",
    "- [x] CI hotfix <!-- hidden -->",
    "    - [x] CI hotfix",
    "\t- [x] CI hotfix",
    " \t- [x] CI hotfix",
    "<pre>\n- [x] CI hotfix\n</pre>",
    "<SCRIPT type='text/plain'>\n- [x] CI hotfix\n</SCRIPT>",
    "<style>\n- [x] CI hotfix\n</style>",
    "<textarea>\n- [x] CI hotfix\n</textarea>",
  ]) {
    assert.equal(hasHotfixCheckbox(body), false, String(body));
  }
  for (const body of [
    "- [x] CI hotfix",
    " ```markdown\n- [x] CI hotfix\n````\n- [X] CI hotfix",
    "~~~~md\n- [x] CI hotfix\n~~~~~\n- [x] CI hotfix",
    "   - [X]\tCI hotfix\t",
    "<!-- hidden\n- [x] CI hotfix\n-->\n\n- [x] CI hotfix",
    "```html\n<!--\n```\n- [x] CI hotfix",
    "```html<!--\n- [x] CI hotfix\n```\n- [x] CI hotfix",
    "<!-- ```\n-->\n- [x] CI hotfix",
    "<pre><!--\n- [x] CI hotfix\n</pre>\n- [x] CI hotfix",
    "    <!--\n\n- [x] CI hotfix",
    "\t<!--\n\n- [x] CI hotfix",
    "<!-- hidden\n    -->\n- [x] CI hotfix",
  ])
    assert.equal(hasHotfixCheckbox(body), true, body);
});
