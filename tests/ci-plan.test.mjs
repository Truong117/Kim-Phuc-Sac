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
import { inputFromEvent, planCi } from "../tools/ci/plan.mjs";

const repo = fileURLToPath(new URL("..", import.meta.url));
const planner = fileURLToPath(new URL("../tools/ci/plan.mjs", import.meta.url));
const sha = (digit) => digit.repeat(40);
const proof = () => ({
  run_id: 108,
  commit: sha("2"),
  tree: sha("4"),
  event: "push",
});
const promotion = (patch = {}) => ({
  eventName: "pull_request",
  baseRef: "main",
  headRef: "staging",
  sameRepo: true,
  verifiedStaging: true,
  stagingProof: proof(),
  evidence: {
    event_name: "pull_request",
    repository: "kps/internal",
    pr_number: 42,
    base_sha: sha("1"),
    head_sha: sha("2"),
    tested_commit: sha("3"),
    tested_tree: sha("4"),
    parents: [sha("1"), sha("2")],
  },
  ...patch,
});
function assertFull(plan) {
  assert.equal(plan.mode, "full");
  assert.deepEqual(plan.files, browserSpecs);
  assert.deepEqual(plan.shards, [1, 2, 3, 4]);
  assert.equal(plan.total_shards, 4);
  assert.equal(plan.container_required, true);
  assert.equal(plan.backend_smoke, false);
  assert.equal(plan.reuse_staging, false);
  assert.equal(plan.source_run_id, null);
  assert.equal("staging_proof" in plan, false);
  assert.equal("background_full" in plan, false);
}

test("registry includes every isolated UI spec exactly once and every planned file exists", () => {
  assert.equal(browserSpecs.length, 27);
  assert.deepEqual(
    [...browserSpecs].sort(),
    readdirSync(path.join(repo, "e2e"))
      .filter((file) => file.endsWith("-ui.spec.ts"))
      .sort(),
  );
  assert.equal(new Set(browserSpecs).size, browserSpecs.length);
  for (const plan of [
    planCi({ eventName: "workflow_dispatch" }),
    planCi(promotion()),
  ]) {
    assert.ok(plan.files.length > 0);
    assert.ok(plan.files.includes(criticalSmokeSpec));
    for (const file of plan.files)
      assert.ok(existsSync(path.join(repo, "e2e", file)), file);
  }
});

test("staging PRs and pushes always run full, including docs, hotfix markers and supplied proof", () => {
  for (const eventName of ["pull_request", "push"]) {
    for (const files of [
      ["README.md"],
      ["src/features/spa/presentation.ts"],
      ["src/docs/new-feature.ts"],
      ["e2e/docs/new-ui.spec.ts"],
      ["src/services/workReportAnalysisService.ts"],
      [],
    ]) {
      assertFull(
        planCi(
          promotion({
            eventName,
            baseRef: "staging",
            headRef: eventName === "push" ? "staging" : "hotfix/display",
            files,
            labels: ["ci:hotfix"],
            body: "- [x] CI hotfix",
            changedLines: 1,
            hasBinaryChanges: false,
          }),
        ),
      );
    }
  }
});

test("manual and unsupported events never reuse staging evidence", () => {
  for (const input of [
    null,
    {},
    promotion({ eventName: "workflow_dispatch" }),
    promotion({ eventName: "pull_request_target" }),
    promotion({ baseRef: "other" }),
    promotion({ fallbackReason: true }),
  ])
    assertFull(planCi(input));
});

test("exact same-repository staging-to-main promotion uses the smoke lane and records accepted proof", () => {
  const input = promotion(),
    before = structuredClone(input),
    plan = planCi(input);
  assert.equal(plan.mode, "main-smoke");
  assert.deepEqual(plan.files, [criticalSmokeSpec]);
  assert.deepEqual(plan.shards, [1]);
  assert.equal(plan.total_shards, 1);
  assert.equal(plan.container_required, false);
  assert.equal(plan.backend_smoke, true);
  assert.equal(plan.reuse_staging, true);
  assert.equal(plan.source_run_id, 108);
  assert.deepEqual(plan.staging_proof, proof());
  assert.ok(Object.isFrozen(plan.staging_proof));
  assert.deepEqual(input, before, "pure planning does not mutate caller data");
  assert.equal(
    planCi(
      promotion({
        stagingProof: { ...proof(), event: "pull_request", pr_number: 41 },
      }),
    ).mode,
    "main-smoke",
  );
});

test("labels, booleans, missing facts and malformed proof cannot enable main smoke", () => {
  for (const patch of [
    { sameRepo: false },
    { sameRepo: undefined },
    { headRef: "hotfix/direct-main" },
    { headRef: "feature/direct-main" },
    { verifiedStaging: false },
    { verifiedStaging: "true" },
    { stagingProof: undefined },
    { stagingProof: true },
    { stagingProof: {} },
    { stagingProof: { ...proof(), run_id: 0 } },
    { stagingProof: { ...proof(), run_id: "108" } },
    { stagingProof: { ...proof(), event: "workflow_dispatch" } },
    { stagingProof: { ...proof(), tree: "0".repeat(40) } },
    { stagingProof: { ...proof(), commit: "--unsafe" } },
    { stagingProof: { ...proof(), pr_number: -1 } },
    { evidence: undefined },
  ]) {
    assertFull(
      planCi(
        promotion({ labels: ["ci:hotfix"], body: "- [x] CI hotfix", ...patch }),
      ),
    );
  }
  for (const patch of [
    { event_name: "push" },
    { repository: "bad/repo/extra" },
    { pr_number: null },
    { tested_commit: "missing" },
    { head_sha: sha("5") },
    { tested_tree: sha("5") },
    { parents: [sha("2"), sha("1")] },
    { parents: [sha("1")] },
  ]) {
    assertFull(
      planCi(promotion({ evidence: { ...promotion().evidence, ...patch } })),
    );
  }
});

test("main pushes need verified staging proof for their actual checkout, with verifier-owned source association", () => {
  const push = promotion({
    eventName: "push",
    headRef: "main",
    evidence: {
      ...promotion().evidence,
      event_name: "push",
      pr_number: null,
      head_sha: sha("3"),
    },
  });
  assert.equal(planCi(push).mode, "main-smoke");
  for (const patch of [
    { verifiedStaging: false },
    { stagingProof: null },
    { headRef: "staging" },
    { forced: true },
    { created: true },
    { deleted: true },
  ])
    assertFull(planCi({ ...push, ...patch }));
  assertFull(
    planCi({ ...push, evidence: { ...push.evidence, tested_tree: sha("6") } }),
  );
  assertFull(
    planCi({
      ...push,
      evidence: { ...push.evidence, tested_commit: sha("7") },
    }),
  );
});

function fixture(t, { additionalMain = false, conflict = false } = {}) {
  const temporaryRoot = path.resolve(process.env.CI_TEST_TMPDIR ?? os.tmpdir());
  const cwd = mkdtempSync(path.join(temporaryRoot, "kps-ci-plan-"));
  t.after(() => {
    assert.equal(path.dirname(path.resolve(cwd)), temporaryRoot);
    assert.match(path.basename(cwd), /^kps-ci-plan-/);
    rmSync(cwd, { recursive: true, force: true });
  });
  const git = (...args) => {
    const run = spawnSync("git", args, { cwd, encoding: "utf8", shell: false });
    assert.equal(run.status, 0, run.stderr);
    return run.stdout.trim();
  };
  const identity = [
    "-c",
    "user.name=CI Test",
    "-c",
    "user.email=ci@example.test",
    "-c",
    "commit.gpgsign=false",
  ];
  const commit = (message) => {
    git("add", ".");
    git(...identity, "commit", "--quiet", "-m", message);
    return git("rev-parse", "HEAD");
  };
  git("init", "--quiet", "--initial-branch=main");
  mkdirSync(path.join(cwd, "e2e"));
  for (const spec of browserSpecs)
    writeFileSync(path.join(cwd, "e2e", spec), "");
  writeFileSync(
    path.join(cwd, "feature.ts"),
    "export const label = 'before';\n",
  );
  const base = commit("baseline");
  git("checkout", "--quiet", "-b", "staging");
  writeFileSync(
    path.join(cwd, "feature.ts"),
    "export const label = 'staging';\n",
  );
  const head = commit("staging full candidate"),
    tree = git("rev-parse", "HEAD^{tree}");
  git("checkout", "--quiet", "main");
  let mainBase = base;
  if (additionalMain || conflict) {
    writeFileSync(
      path.join(cwd, conflict ? "feature.ts" : "main-only.md"),
      conflict ? "export const label = 'main';\n" : "Additional main change.\n",
    );
    mainBase = commit("additional main change");
  }
  if (conflict) {
    const merge = spawnSync(
      "git",
      [...identity, "merge", "--no-ff", head, "-m", "conflicting promotion"],
      { cwd, encoding: "utf8", shell: false },
    );
    assert.equal(merge.status, 1);
  } else {
    git(
      ...identity,
      "merge",
      "--quiet",
      "--no-ff",
      head,
      "-m",
      `promotion\n\nparent ${sha("a")}\ntree ${sha("b")}`,
    );
  }
  return {
    cwd,
    git,
    base,
    mainBase,
    head,
    tree,
    merge: git("rev-parse", "HEAD"),
    proof: { run_id: 108, commit: head, tree, event: "push" },
  };
}

function prEvent(f, { base = "main", head = "staging", fork = false } = {}) {
  return {
    number: 42,
    pull_request: {
      body: "- [x] CI hotfix",
      labels: [{ name: "ci:hotfix" }],
      base: { ref: base, sha: f.mainBase, repo: { full_name: "kps/internal" } },
      head: {
        ref: head,
        sha: f.head,
        repo: { full_name: fork ? "external/fork" : "kps/internal" },
      },
    },
  };
}

function cli(
  f,
  event,
  {
    eventName = "pull_request",
    verified = "true",
    stagingProof = JSON.stringify(f.proof),
    ...patch
  } = {},
) {
  const eventPath = path.join(f.cwd, "event.json"),
    outputPath = path.join(f.cwd, "outputs.txt"),
    summaryPath = path.join(f.cwd, "summary.md");
  writeFileSync(
    eventPath,
    typeof event === "string" ? event : JSON.stringify(event),
  );
  writeFileSync(outputPath, "");
  const env = {
    ...process.env,
    GITHUB_EVENT_NAME: eventName,
    GITHUB_EVENT_PATH: eventPath,
    GITHUB_REPOSITORY: "kps/internal",
    GITHUB_SHA: f.git("rev-parse", "HEAD"),
    GITHUB_BASE_REF: "",
    GITHUB_HEAD_REF: "",
    GITHUB_OUTPUT: outputPath,
    GITHUB_STEP_SUMMARY: summaryPath,
    CI_VERIFIED_STAGING: verified,
    CI_STAGING_PROOF: stagingProof,
    ...patch,
  };
  const run = spawnSync(process.execPath, [planner], {
    cwd: f.cwd,
    env,
    encoding: "utf8",
    shell: false,
  });
  assert.equal(run.status, 0, run.stderr);
  const plan = JSON.parse(
    readFileSync(path.join(f.cwd, ".ci/plan.json"), "utf8"),
  );
  const outputs = Object.fromEntries(
    readFileSync(outputPath, "utf8")
      .trimEnd()
      .split(/\r?\n/)
      .map((line) => [
        line.slice(0, line.indexOf("=")),
        line.slice(line.indexOf("=") + 1),
      ]),
  );
  return {
    plan,
    outputs,
    env,
    run,
    summary: readFileSync(summaryPath, "utf8"),
  };
}

test("CLI accepts an exact real staging promotion and freezes factual merge evidence", (t) => {
  const f = fixture(t),
    event = prEvent(f),
    { plan, outputs, env, summary } = cli(f, event);
  assert.equal(plan.mode, "main-smoke");
  assert.deepEqual(plan.staging_proof, f.proof);
  assert.deepEqual(plan.evidence, {
    event_name: "pull_request",
    repository: "kps/internal",
    pr_number: 42,
    base_sha: f.mainBase,
    head_sha: f.head,
    tested_commit: f.merge,
    tested_tree: f.tree,
    parents: [f.mainBase, f.head],
  });
  assert.deepEqual(Object.keys(outputs), [
    "mode",
    "reason",
    "matrix",
    "total_shards",
    "container_required",
    "backend_smoke",
    "reuse_staging",
    "source_run_id",
  ]);
  assert.deepEqual(JSON.parse(outputs.matrix), { shard: [1] });
  assert.equal(outputs.source_run_id, "108");
  assert.equal(outputs.reuse_staging, "true");
  assert.equal(outputs.container_required, "false");
  assert.match(summary, /Reused full staging run: 108/);
  const input = inputFromEvent(event, env, f.cwd);
  assert.ok(Object.isFrozen(input.evidence));
  assert.ok(Object.isFrozen(input.evidence.parents));
  assert.throws(() =>
    inputFromEvent(event, { ...env, GITHUB_SHA: f.head }, f.cwd),
  );
});

test("CLI falls back to full without complete valid proof, or with mismatched event identity", (t) => {
  const f = fixture(t),
    event = prEvent(f);
  for (const options of [
    { verified: "false" },
    { verified: "true", stagingProof: "" },
    { stagingProof: "not JSON" },
    { stagingProof: JSON.stringify({ ...f.proof, commit: sha("a") }) },
    { stagingProof: JSON.stringify({ ...f.proof, tree: sha("b") }) },
    { GITHUB_SHA: f.head },
    { GITHUB_BASE_REF: "staging" },
    { GITHUB_REPOSITORY: "other/repo" },
  ]) {
    const { plan, outputs } = cli(f, event, options);
    assertFull(plan);
    assert.equal(outputs.source_run_id, "");
    assert.equal(outputs.reuse_staging, "false");
  }
  assertFull(cli(f, prEvent(f, { fork: true })).plan);
  assertFull(cli(f, "{bad json").plan);
});

test("CLI runs staging fully even for old hotfix opt-in and supplied promotion proof", (t) => {
  const f = fixture(t);
  assertFull(
    cli(f, prEvent(f, { base: "staging", head: "hotfix/display" })).plan,
  );
  f.git("checkout", "--quiet", "staging");
  const { plan } = cli(
    f,
    {
      ref: "refs/heads/staging",
      before: f.base,
      after: f.head,
      repository: { full_name: "kps/internal" },
    },
    { eventName: "push" },
  );
  assertFull(plan);
  assert.equal(plan.evidence.tested_commit, f.head);
});

test("CLI permits a main push only when staging proof matches its actual tree", (t) => {
  const f = fixture(t),
    event = {
      ref: "refs/heads/main",
      before: f.mainBase,
      after: f.merge,
      repository: { full_name: "kps/internal" },
    };
  assert.equal(cli(f, event, { eventName: "push" }).plan.mode, "main-smoke");
  for (const patch of [
    { forced: true },
    { created: true },
    { deleted: true },
    { before: "0".repeat(40) },
    { after: sha("a") },
  ])
    assertFull(cli(f, { ...event, ...patch }, { eventName: "push" }).plan);
});

test("additional main-only content keeps both promotion PR and push full, even when it is documentation", (t) => {
  const f = fixture(t, { additionalMain: true });
  assert.notEqual(f.git("rev-parse", "HEAD^{tree}"), f.tree);
  const result = cli(f, prEvent(f));
  assertFull(result.plan);
  assert.equal(
    result.plan.evidence.base_sha,
    f.mainBase,
    "preserve original PR base rather than merge-base",
  );
  assertFull(
    cli(
      f,
      {
        ref: "refs/heads/main",
        before: f.mainBase,
        after: f.merge,
        repository: { full_name: "kps/internal" },
      },
      { eventName: "push" },
    ).plan,
  );
});

test("a conflicting promotion cannot manufacture merge evidence from a base checkout", (t) => {
  const f = fixture(t, { conflict: true });
  assertFull(cli(f, prEvent(f)).plan);
});

test("manual CLI runs always execute full coverage despite valid reuse variables", (t) => {
  const f = fixture(t);
  assertFull(cli(f, {}, { eventName: "workflow_dispatch" }).plan);
});
