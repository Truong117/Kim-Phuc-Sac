import { spawnSync } from "node:child_process";
import {
  appendFileSync,
  mkdirSync,
  readFileSync,
  writeFileSync,
} from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { browserSpecs, criticalSmokeSpec } from "./browser-suites.mjs";

const suiteSet = new Set(browserSpecs);
const reportSpecs = [
  "report-validation-ui.spec.ts",
  "report-holidays-ui.spec.ts",
  "locked-report-amendment-ui.spec.ts",
  "task-report-progress-ui.spec.ts",
  "task-progress-reconciliation-ui.spec.ts",
  "facebook-post-picker-ui.spec.ts",
  "personal-weekly-report-ui.spec.ts",
  "report-period-tabs-ui.spec.ts",
  "reported-sales-totals-ui.spec.ts",
  "personal-report-mail-ui.spec.ts",
  "weekly-ai-reader-ui.spec.ts",
  "daily-document-reader-ui.spec.ts",
  "dashboard-weekly-reporting-ui.spec.ts",
  "mail-compose-ui.spec.ts",
];
const mailSpecs = [
  "personal-report-mail-ui.spec.ts",
  "mail-foundation-ui.spec.ts",
  "mail-compose-ui.spec.ts",
  "mail-history-ui.spec.ts",
  "report-automation-monitor-ui.spec.ts",
  "reminder-mail-test-ui.spec.ts",
];
const integrationSpecs = [
  "integrations-persistence-ui.spec.ts",
  "social-metrics-ui.spec.ts",
  "facebook-analytics-ui.spec.ts",
  ...mailSpecs,
];

// Spending and access controls always retain the complete regression gate.
const riskyName =
  /auth|permission|membership|security|gateway|budget|cost|wallet|lease|retry|spend|billing|credential|secret|token|oauth|policy|guard|eligibility|access|scope|participation|regenerat|workreportanalysis/i;
const sharedPath =
  /^(?:\.github\/|tools\/|deployment\/|backend\/(?:config|bootstrap|routes|database|docker|scripts)\/|backend\/app\/(?:Http\/(?:Middleware|Controllers\/AI)|Policies|Providers|Services\/AI)\/|src\/(?:layout|context|i18n|locales|icons)\/|src\/components\/(?:ui|form|common|header)\/)/i;
const sharedFile =
  /^(?:AGENTS\.md|(?:backend\/)?(?:package(?:-lock)?\.json|composer\.(?:json|lock)|Dockerfile|\.dockerignore|\.env(?:\..*)?)|src\/(?:App\.tsx|main\.tsx|index\.css)|src\/services\/(?:apiClient|navigationService|workspaceService|userService|accountService|notificationService)\.ts|src\/hooks\/(?:useModal|useClickOutside|useNotifications)\.ts|src\/utils\/(?:index|dateOnly|workspace)\.ts|src\/types\/(?:user|userManagement|workspace|notifications)\.ts)$/i;
const configFile =
  /(?:^|\/)(?:[^/]*\.config\.[^/]+|tsconfig[^/]*\.json|render\.ya?ml|vercel\.mjs|phpunit\.xml|artisan)$/i;

// Report presentation, period controls, exports and types cross the personal,
// company, daily-document and mail readers. AI state and mutation clients also
// initiate paid work. Keep their full gate ahead of feature-name matching.
const sharedReportingPath =
  /^src\/(?:components\/reports\/|(?:pages|components)\/ai\/|(?:utils|types|hooks)\/[^/]*report[^/]*\.(?:ts|tsx)$|services\/(?:ai[^/]*|workReportAnalysisService|dailyDocumentService)\.ts$|hooks\/(?:useAi[^/]*|useDailyDocuments)\.ts$|types\/dailyDocument\.ts$|utils\/(?:analysisRegeneration|workAnalysisRoute|nextDayPlan|syncReportTextAreas)\.ts$)/i;

// Mail/social services own credentials, delivery and paid AI outside Services/AI.
// Keep that boundary (including new services) full; pure mail presentation and
// neighboring display components can still use their domain suites.
const sensitiveIntegrationPath =
  /^backend\/app\/(?:Services\/(?:Mail\/(?!MailPresentation\.php$)|Social\/|Integrations\/)|Http\/(?:Controllers|Requests)\/Integrations\/|Models\/(?:MailConnection|MailMessage|SocialConnection|IntegrationEntry|FacebookAnalyticsAnalysis)\.php$|Jobs\/AnalyzeFacebookAnalytics\.php$)/i;
const sensitiveIntegrationUi =
  /^src\/(?:services\/(?:mailService|facebookAnalyticsService|integrationService)\.ts|components\/(?:mail\/MailWorkspace\.tsx|integrations\/(?:SocialConnectionForm\.tsx|SocialMetricsPanel\.tsx|IntegrationDialog\.tsx|model\.ts)|social-analytics\/AnalyticsAiPanel\.tsx)|pages\/SocialAnalytics\/FacebookAnalytics\.tsx)$/i;

const reportDomainNames = new Set([
  "reportservice",
  "personalreportservice",
  "personalweeklyreportservice",
  "workreportdraftstorage",
  "workreportservice",
  "reportclock",
  "reportcalendar",
  "reportholidayservice",
  "reportholidaycontroller",
  "savereportholidayrequest",
  "deletereportholidayrequest",
  "lockedreportamendments",
  "reportcomment",
  "reportholiday",
  "dailyreport",
  "dailyreportitem",
]);

function normalizePaths(files) {
  if (!Array.isArray(files)) return null;
  const normalized = [];
  for (const file of files) {
    if (typeof file !== "string") return null;
    const value = file.replaceAll("\\", "/").replace(/^\.\//, "");
    if (
      !value ||
      /[\x00-\x1f\x7f]/.test(value) ||
      value.startsWith("/") ||
      /^[a-z]:/i.test(value) ||
      value.split("/").some((part) => !part || part === "." || part === "..")
    )
      return null;
    normalized.push(value);
  }
  return [...new Set(normalized)].sort();
}

function isDocumentation(file) {
  return (
    /(?:^|\/)(?:docs?|documentation)\//i.test(file) ||
    /\.(?:md|mdx|rst|txt)$/i.test(file)
  );
}

// Frontend rules are constrained to feature folders or known feature filenames.
// Backend rules explicitly cover domain classes; a new backend area runs full.
function domainSuites(file) {
  const lower = file.toLowerCase();
  if (lower.startsWith("e2e/")) {
    const spec = file.slice(4);
    return suiteSet.has(spec) ? [spec] : null;
  }
  const frontend =
    /^src\/(?:pages|components|features|services|types|utils|hooks|mocks)\//.test(
      lower,
    );
  const backend =
    /^backend\/(?:app\/(?:Http\/(?:Controllers|Requests)|Services|Models|Jobs)|tests\/(?:Feature|Unit))\//i.test(
      file,
    );
  const unitTest = /^tests\/[^/]+\.test\.mjs$/.test(lower);
  if (!frontend && !backend && !unitTest) return null;
  const name = path.posix
    .basename(file)
    .replace(/(?:\.test\.mjs|\.[^.]+)$/, "");
  const featurePath = lower.replace(
    /^(?:src\/(?:pages|components|features)|backend\/app\/(?:Http\/(?:Controllers|Requests)|Services))\//,
    "",
  );
  if (/^(?:spa\/)/.test(featurePath) || /^(?:use)?spa/i.test(name))
    return ["spa-ui.spec.ts"];
  if (
    /^(?:customers|crm)\//.test(featurePath) ||
    /^(?:use)?(?:crm|customerCare|careReports)/i.test(name)
  )
    return ["crm-ui.spec.ts", "report-validation-ui.spec.ts"];
  if (
    /^(?:integrations)\//.test(featurePath) ||
    /^(?:use)?integration/i.test(name)
  )
    return integrationSpecs;
  if (
    /^(?:mail)\//.test(featurePath) ||
    /^(?:use)?(?:mail|outboundMail|personalReportMail|personalWeeklyMail|reportMail|reportAutomation|dailyReportReminder|reminderMail)/i.test(
      name,
    )
  )
    return mailSpecs;
  if (
    /^(?:socialanalytics|social)\//.test(featurePath) ||
    /^(?:use)?(?:facebook|social)/i.test(name)
  )
    return [
      "facebook-analytics-ui.spec.ts",
      "facebook-post-picker-ui.spec.ts",
      "social-metrics-ui.spec.ts",
      "integrations-persistence-ui.spec.ts",
    ];
  if (/^(?:use)?(?:dailyDocument)/i.test(name))
    return ["daily-document-reader-ui.spec.ts"];
  if (
    /^(?:use)?(?:workReportAnalysis|workAnalysisRoute|analysisRegeneration)/i.test(
      name,
    ) ||
    /weekly-ai-reader/i.test(name)
  )
    return ["weekly-ai-reader-ui.spec.ts"];
  if (
    /^(?:dashboard)\//.test(featurePath) ||
    /^(?:dashboard|weeklyReporting)/i.test(name)
  )
    return [
      "dashboard-weekly-reporting-ui.spec.ts",
      "personal-weekly-report-ui.spec.ts",
    ];
  if (
    /^(?:tasks)\//.test(featurePath) ||
    /^(?:task|reportTask|assignedReportTask)/i.test(name)
  )
    return [
      "task-report-progress-ui.spec.ts",
      "task-progress-reconciliation-ui.spec.ts",
      "report-validation-ui.spec.ts",
    ];
  if (/^(?:use)?reportHoliday/i.test(name))
    return reportDomainNames.has(name.toLowerCase()) ? reportSpecs : null;
  if (/^(?:lockedReport|amendLockedReport)/i.test(name))
    return reportDomainNames.has(name.toLowerCase()) ? reportSpecs : null;
  if (/^(?:personalWeeklyReport|personalReportWeek)/i.test(name))
    return reportDomainNames.has(name.toLowerCase()) ? reportSpecs : null;
  if (
    /^(?:reports)\//.test(featurePath) ||
    reportDomainNames.has(name.toLowerCase())
  )
    return reportSpecs;
  // Weekly-planning flows are not in the isolated suite; never imply that the
  // weekly AI report reader covers them.
  return null;
}

function result(
  mode,
  reason,
  selected = browserSpecs,
  containerRequired = false,
) {
  const files = browserSpecs.filter((spec) => selected.includes(spec));
  const shards =
    mode === "full"
      ? [1, 2, 3, 4]
      : mode === "postmerge-smoke" || files.length < 3
        ? [1]
        : [1, 2];
  return {
    mode,
    reason,
    files,
    shards,
    total_shards: shards.length,
    background_full: mode === "hotfix",
    container_required: mode === "full" || containerRequired,
    backend_smoke: mode === "postmerge-smoke",
  };
}

/** Pure policy decision. Invalid or unrecognized input always retains full CI. */
export function planCi(input) {
  const full = (reason) => result("full", reason);
  if (!input || typeof input !== "object") return full("Missing CI event data");
  if (input.fallbackReason)
    return full("Event or git diff could not be verified");
  const { eventName, sameRepo, labels = [] } = input;
  const baseRef =
    typeof input.baseRef === "string"
      ? input.baseRef.replace(/^refs\/heads\//, "")
      : "";
  const headRef =
    typeof input.headRef === "string"
      ? input.headRef.replace(/^refs\/heads\//, "")
      : "";
  if (eventName === "workflow_dispatch")
    return full("Manual runs execute the complete suite");
  if (!["pull_request", "push"].includes(eventName))
    return full("Unsupported CI event");
  if (
    !["main", "staging"].includes(baseRef) ||
    !headRef ||
    !Array.isArray(labels) ||
    labels.some((label) => typeof label !== "string") ||
    (eventName === "pull_request" && typeof sameRepo !== "boolean")
  )
    return full("Malformed CI event data");
  const files = normalizePaths(input.files);
  const deleted = normalizePaths(input.deletedFiles ?? []);
  if (!files || !deleted || !Array.isArray(input.renamedFiles ?? []))
    return full("Malformed changed paths");
  if (!files.length) return full("No verified changed paths");
  if (deleted.length || input.renamedFiles?.length)
    return full("Deletion or rename requires complete coverage");
  if (
    files.some(
      (file) =>
        riskyName.test(file) ||
        sharedPath.test(file) ||
        sharedFile.test(file) ||
        sharedReportingPath.test(file) ||
        sensitiveIntegrationPath.test(file) ||
        sensitiveIntegrationUi.test(file) ||
        configFile.test(file),
    )
  )
    return full("Shared infrastructure or security-sensitive change");
  const selected = new Set([criticalSmokeSpec]);
  const containerRequired = files.some((file) =>
    /^backend\/(?:app|public|resources)\//i.test(file),
  );
  for (const file of files) {
    if (isDocumentation(file)) continue;
    const suites = domainSuites(file);
    if (!suites?.length)
      return full("Changed path has no isolated browser coverage");
    suites.forEach((spec) => selected.add(spec));
  }
  if (eventName === "push") {
    if (headRef !== baseRef)
      return full("Push branch identity could not be verified");
    if (input.verifiedMerge !== true)
      return full(
        "Push has no verified successful pull request; complete coverage required",
      );
    return result(
      "postmerge-smoke",
      "Recognized post-merge change; run critical browser and backend smoke",
      [criticalSmokeSpec],
      containerRequired,
    );
  }
  const hotfixRoute =
    (baseRef === "staging" && /^hotfix\/.+/.test(headRef)) ||
    (baseRef === "main" && headRef === "staging");
  const boundedPatch =
    Number.isSafeInteger(input.changedLines) &&
    input.changedLines >= 0 &&
    input.changedLines <= 400 &&
    input.hasBinaryChanges === false;
  if (
    sameRepo &&
    labels.includes("ci:hotfix") &&
    hotfixRoute &&
    files.length <= 12 &&
    boundedPatch
  ) {
    return result(
      "hotfix",
      "Controlled hotfix route; targeted gate with complete background regression",
      [...selected],
      containerRequired,
    );
  }
  if (baseRef === "main")
    return full("Pull requests into main require complete coverage");
  return result(
    "targeted",
    selected.size === 1
      ? "Documentation-only change; run critical smoke"
      : "Mapped feature change; run affected suites and critical smoke",
    [...selected],
    containerRequired,
  );
}

function git(args, cwd) {
  const command = spawnSync("git", args, {
    cwd,
    encoding: "utf8",
    shell: false,
    maxBuffer: 16 * 1024 * 1024,
  });
  if (command.error || command.status !== 0)
    throw new Error("Git evidence unavailable");
  return command.stdout.trimEnd();
}

function knownCommit(value, cwd) {
  if (
    typeof value !== "string" ||
    !/^[a-f0-9]{40}(?:[a-f0-9]{24})?$/i.test(value)
  )
    throw new Error("Invalid commit identity");
  git(["cat-file", "-e", `${value}^{commit}`], cwd);
  return value;
}

function checkoutEvidence(env, cwd, metadata = {}) {
  const testedCommit = knownCommit(git(["rev-parse", "HEAD"], cwd), cwd);
  const commit = git(["cat-file", "-p", testedCommit], cwd);
  const headers = commit.split(/\r?\n\r?\n/, 1)[0];
  const tree = /^tree ([a-f0-9]{40}(?:[a-f0-9]{24})?)$/m.exec(headers)?.[1];
  if (!tree) throw new Error("Commit tree unavailable");
  const parents = [
    ...headers.matchAll(/^parent ([a-f0-9]{40}(?:[a-f0-9]{24})?)$/gm),
  ].map((match) => match[1]);
  return Object.freeze({
    event_name: env.GITHUB_EVENT_NAME ?? null,
    repository: metadata.repository ?? env.GITHUB_REPOSITORY ?? null,
    pr_number: metadata.prNumber ?? null,
    base_sha: metadata.baseSha ?? null,
    head_sha: metadata.headSha ?? null,
    tested_commit: testedCommit,
    tested_tree: tree,
    parents: Object.freeze(parents),
  });
}

/** Parse NUL-delimited git output so spaces, quoting and renames stay explicit. */
export function parseNameStatus(output) {
  const tokens = output.split("\0");
  if (tokens.at(-1) === "") tokens.pop();
  const files = [],
    deletedFiles = [],
    renamedFiles = [];
  for (let index = 0; index < tokens.length;) {
    const status = tokens[index++];
    if (!/^(?:A|M|D|R\d+)$/.test(status))
      throw new Error("Unsupported git change status");
    const first = tokens[index++];
    if (!first) throw new Error("Incomplete git diff");
    files.push(first);
    if (status === "D") deletedFiles.push(first);
    if (status.startsWith("R")) {
      const second = tokens[index++];
      if (!second) throw new Error("Incomplete rename");
      files.push(second);
      renamedFiles.push({ from: first, to: second });
    }
  }
  return { files, deletedFiles, renamedFiles };
}

export function parseNumstat(output) {
  let changedLines = 0;
  let hasBinaryChanges = false;
  for (const record of output.split("\0").filter(Boolean)) {
    const match = /^(\d+|-)\t(\d+|-)\t(.+)$/s.exec(record);
    if (!match) throw new Error("Malformed git line statistics");
    if (match[1] === "-" || match[2] === "-") hasBinaryChanges = true;
    else changedLines += Number(match[1]) + Number(match[2]);
    if (!Number.isSafeInteger(changedLines))
      throw new Error("Invalid git line statistics");
  }
  return { changedLines, hasBinaryChanges };
}

export function hasHotfixCheckbox(body) {
  if (typeof body !== "string") return false;
  let fence;
  let comment = false;
  let rawBlock;
  for (const line of body.split(/\r?\n/)) {
    if (fence) {
      const closing = /^ {0,3}(`{3,}|~{3,})[\t ]*$/.exec(line)?.[1];
      if (
        closing &&
        closing[0] === fence.character &&
        closing.length >= fence.length
      )
        fence = undefined;
      continue;
    }
    if (rawBlock) {
      if (new RegExp(`</${rawBlock}\\s*>`, "i").test(line))
        rawBlock = undefined;
      continue;
    }
    if (!comment) {
      if (/^(?: {4}| {0,3}\t)/.test(line)) continue;
      const opening = /^ {0,3}(`{3,}|~{3,})/.exec(line)?.[1];
      if (opening) {
        fence = { character: opening[0], length: opening.length };
        continue;
      }
      const rawOpening = /^ {0,3}<(pre|script|style|textarea)(?=[\t >])/i.exec(
        line,
      )?.[1];
      if (rawOpening) {
        if (!new RegExp(`</${rawOpening}\\s*>`, "i").test(line))
          rawBlock = rawOpening;
        continue;
      }
    }
    // Comments cannot start inside fenced/raw code, and comment text cannot
    // open a fence. Ignore the whole comment-containing line, including any
    // trailing marker, rather than manufacturing a checkbox by stripping HTML.
    if (comment || line.includes("<!--") || line.includes("-->")) {
      for (const marker of line.matchAll(/<!--|-->/g))
        comment = marker[0] === "<!--";
      continue;
    }
    if (/^ {0,3}-[\t ]+\[[xX]\][\t ]+CI hotfix[\t ]*$/.test(line)) return true;
  }
  return false;
}

export function inputFromEvent(event, env = process.env, cwd = process.cwd()) {
  const eventName = env.GITHUB_EVENT_NAME;
  if (!event || typeof event !== "object" || Array.isArray(event))
    throw new Error("Malformed event");
  if (eventName === "workflow_dispatch")
    return { eventName, evidence: checkoutEvidence(env, cwd) };
  const checkedOut = knownCommit(env.GITHUB_SHA, cwd);
  if (git(["rev-parse", "HEAD"], cwd) !== checkedOut)
    throw new Error("Checkout identity mismatch");
  let baseRef,
    headRef,
    base,
    head,
    sameRepo,
    originalBase,
    repository = env.GITHUB_REPOSITORY ?? event.repository?.full_name,
    prNumber,
    labels = [];
  if (eventName === "pull_request") {
    const pr = event.pull_request;
    if (
      !pr ||
      typeof pr.base?.ref !== "string" ||
      typeof pr.head?.ref !== "string" ||
      typeof pr.base.repo?.full_name !== "string" ||
      typeof pr.head.repo?.full_name !== "string" ||
      !pr.base.repo.full_name ||
      !pr.head.repo.full_name ||
      !Array.isArray(pr.labels) ||
      pr.labels.some((label) => typeof label?.name !== "string") ||
      (pr.body != null && typeof pr.body !== "string")
    )
      throw new Error("Malformed pull request");
    prNumber = event.number ?? pr.number;
    if (
      !Number.isSafeInteger(prNumber) ||
      prNumber <= 0 ||
      (repository && repository !== pr.base.repo.full_name)
    )
      throw new Error("Pull request identity mismatch");
    repository = pr.base.repo.full_name;
    baseRef = pr.base.ref;
    headRef = pr.head.ref;
    if (
      (env.GITHUB_BASE_REF && env.GITHUB_BASE_REF !== baseRef) ||
      (env.GITHUB_HEAD_REF && env.GITHUB_HEAD_REF !== headRef)
    )
      throw new Error("Branch identity mismatch");
    sameRepo = pr.base.repo.full_name === pr.head.repo.full_name;
    labels = pr.labels.map((label) => label.name);
    if (hasHotfixCheckbox(pr.body)) {
      labels.push("ci:hotfix");
    }
    base = knownCommit(pr.base.sha, cwd);
    originalBase = base;
    head = knownCommit(pr.head.sha, cwd);
    const merge = knownCommit(env.GITHUB_SHA, cwd);
    git(["merge-base", "--is-ancestor", base, merge], cwd);
    git(["merge-base", "--is-ancestor", head, merge], cwd);
    base = knownCommit(git(["merge-base", base, head], cwd), cwd);
  } else if (eventName === "push") {
    if (
      typeof event.ref !== "string" ||
      !event.ref.startsWith("refs/heads/") ||
      event.deleted
    )
      throw new Error("Malformed push");
    baseRef = headRef = event.ref.slice("refs/heads/".length);
    if (/^0+$/.test(event.before ?? ""))
      throw new Error("Push has no previous commit");
    base = knownCommit(event.before, cwd);
    originalBase = base;
    head = knownCommit(event.after, cwd);
    if (
      env.GITHUB_REPOSITORY &&
      event.repository?.full_name &&
      env.GITHUB_REPOSITORY !== event.repository.full_name
    )
      throw new Error("Repository identity mismatch");
    if (checkedOut !== head) throw new Error("Push head mismatch");
  } else {
    throw new Error("Unsupported event");
  }
  const changes = parseNameStatus(
    git(
      ["diff", "--name-status", "-z", "--find-renames", base, head, "--"],
      cwd,
    ),
  );
  const size = parseNumstat(
    git(["diff", "--numstat", "-z", "--no-renames", base, head, "--"], cwd),
  );
  return {
    eventName,
    baseRef,
    headRef,
    sameRepo,
    labels,
    verifiedMerge: env.CI_VERIFIED_MERGE === "true",
    evidence: checkoutEvidence(env, cwd, {
      repository,
      prNumber,
      baseSha: originalBase,
      headSha: head,
    }),
    ...changes,
    ...size,
  };
}

export function runCli(env = process.env, cwd = process.cwd()) {
  let input;
  try {
    if (!env.GITHUB_EVENT_PATH) throw new Error("Missing event path");
    input = inputFromEvent(
      JSON.parse(readFileSync(env.GITHUB_EVENT_PATH, "utf8")),
      env,
      cwd,
    );
  } catch {
    console.warn(
      "CI diff evidence unavailable; retaining all regression checks.",
    );
    input = { fallbackReason: true };
  }
  let evidence = input.evidence;
  if (!evidence) {
    try {
      evidence = checkoutEvidence(env, cwd);
    } catch {
      evidence = {
        event_name: env.GITHUB_EVENT_NAME ?? null,
        repository: env.GITHUB_REPOSITORY ?? null,
        pr_number: null,
        base_sha: null,
        head_sha: null,
        tested_commit: null,
        tested_tree: null,
        parents: [],
      };
    }
  }
  const plan = { ...planCi(input), evidence };
  // A registry typo must fail planning instead of silently dropping coverage.
  for (const spec of plan.files) readFileSync(path.join(cwd, "e2e", spec));
  mkdirSync(path.join(cwd, ".ci"), { recursive: true });
  writeFileSync(
    path.join(cwd, ".ci", "plan.json"),
    `${JSON.stringify(plan, null, 2)}\n`,
  );
  const outputs = {
    mode: plan.mode,
    reason: plan.reason,
    matrix: JSON.stringify({ shard: plan.shards }),
    total_shards: plan.total_shards,
    background_full: plan.background_full,
    container_required: plan.container_required,
    backend_smoke: plan.backend_smoke,
  };
  if (env.GITHUB_OUTPUT)
    appendFileSync(
      env.GITHUB_OUTPUT,
      Object.entries(outputs)
        .map(([key, value]) => `${key}=${value}\n`)
        .join(""),
    );
  if (env.GITHUB_STEP_SUMMARY)
    appendFileSync(
      env.GITHUB_STEP_SUMMARY,
      `### CI test plan\n\n- Mode: **${plan.mode}**\n- Reason: ${plan.reason}\n- Browser suites: ${plan.files.length}; shards: ${plan.total_shards}\n- Complete background regression: ${plan.background_full}\n- Container validation: ${plan.container_required}\n\n`,
    );
  console.log(
    `CI plan: ${plan.mode}; ${plan.files.length} browser suites; ${plan.total_shards} shards. ${plan.reason}`,
  );
  return plan;
}

if (
  process.argv[1] &&
  path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
)
  runCli();
