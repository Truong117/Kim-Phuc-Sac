import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import test from "node:test";
import {
  verifyMainPromotion,
  decodePlanArchive,
} from "../tools/ci/verify-merge.mjs";
import { browserSpecs } from "../tools/ci/browser-suites.mjs";
import { planCi } from "../tools/ci/plan.mjs";

const hash = (digit) => digit.repeat(40);
const names = [
  "Frontend checks",
  "Frontend browser tests",
  "Frontend",
  "Backend",
  "Backend container build",
];
const commitText = ({ tree, parents }) =>
  `tree ${tree}\n${parents.map((parent) => `parent ${parent}\n`).join("")}author CI <ci@example.test> 1 +0000\ncommitter CI <ci@example.test> 1 +0000\n\nfixture\n`;

function fixture({
  source = "push",
  eventName = "pull_request",
  topology = {},
} = {}) {
  const ids = {
    base: hash("1"),
    staging: hash("2"),
    checkout: hash("3"),
    tree: hash("4"),
    sourceBase: hash("5"),
    feature: hash("6"),
    tested: hash("7"),
    otherTree: hash("8"),
    ...topology,
  };
  const {
    base,
    staging,
    checkout,
    tree,
    sourceBase,
    feature,
    tested,
    otherTree,
  } = ids;
  const repository = "example/kps";
  const repo = { full_name: repository };
  const promotion = {
    number: 20,
    state: eventName === "push" ? "closed" : "open",
    merged: eventName === "push",
    merge_commit_sha: checkout,
    base: { ref: "main", sha: base, repo: { ...repo } },
    head: { ref: "staging", sha: staging, repo: { ...repo } },
  };
  const sourcePr = {
    number: 10,
    state: "closed",
    merged: true,
    merge_commit_sha: staging,
    base: { ref: "staging", sha: sourceBase, repo: { ...repo } },
    head: { ref: "feature/report", sha: feature, repo: { ...repo } },
  };
  const event =
    eventName === "push"
      ? {
          ref: "refs/heads/main",
          before: base,
          after: checkout,
          forced: false,
          repository: repo,
        }
      : { number: 20, pull_request: promotion };
  const makeRun = (id, event, commit, branch) => ({
    id,
    event,
    head_sha: commit,
    head_branch: branch,
    status: "completed",
    updated_at: "2026-12-18T12:00:00Z",
    run_started_at: "2026-12-18T11:55:00Z",
    conclusion: "success",
    path: ".github/workflows/ci.yml",
    repository: { ...repo },
    head_repository: { ...repo },
  });
  const pushRun = makeRun(200, "push", staging, "staging");
  const prRun = makeRun(100, "pull_request", feature, sourcePr.head.ref);
  const makeJobs = (pr) =>
    [
      ...names,
      "Test plan",
      ...[1, 2, 3, 4].map((index) => `Browser shard ${index}/4`),
    ]
      .map((name) => ({ name, status: "completed", conclusion: "success" }))
      .concat({
        name: "Branch policy",
        status: "completed",
        conclusion: pr ? "success" : "skipped",
      });
  const makeArtifacts = (id) => [
    {
      id: id * 10 + 1,
      name: "ci-test-plan",
      expired: false,
      size_in_bytes: 2000,
      workflow_run: { id },
    },
    {
      id: id * 10 + 2,
      name: "ci-frontend-build",
      expired: false,
      size_in_bytes: 20000,
      workflow_run: { id },
    },
  ];
  const makePlan = (event) => ({
    mode: "full",
    files: [...browserSpecs],
    shards: [1, 2, 3, 4],
    total_shards: 4,
    backend_smoke: false,
    container_required: true,
    background_full: false,
    evidence: {
      event_name: event,
      repository,
      pr_number: event === "push" ? null : sourcePr.number,
      base_sha: sourceBase,
      head_sha: event === "push" ? staging : feature,
      tested_commit: event === "push" ? staging : tested,
      tested_tree: tree,
      parents: [sourceBase, feature],
    },
  });
  const state = {
    ...ids,
    repository,
    promotion,
    sourcePr,
    pushRun,
    prRun,
    pushRuns: source === "push" ? [pushRun] : [],
    prRuns: [prRun],
    pushJobs: makeJobs(false),
    prJobs: makeJobs(true),
    pushArtifacts: makeArtifacts(200),
    prArtifacts: makeArtifacts(100),
    pushPlan: makePlan("push"),
    prPlan: makePlan("pull_request"),
    calls: [],
    associatedMain: [promotion],
    associatedStaging: [sourcePr],
    conflict: false,
    commits: new Map([
      [base, { tree: otherTree, parents: [hash("9")] }],
      [staging, { tree, parents: [sourceBase, feature] }],
      [checkout, { tree, parents: [base, staging] }],
      [tested, { tree, parents: [sourceBase, feature] }],
    ]),
    apiCommits: new Map([
      [
        tested,
        {
          sha: tested,
          tree: { sha: tree },
          parents: [sourceBase, feature].map((sha) => ({ sha })),
        },
      ],
    ]),
  };
  state.input = {
    eventName,
    event,
    repository,
    checkedOutSha: checkout,
    git(args) {
      state.calls.push(args);
      if (args[0] === "rev-parse" && args[1] === "HEAD") return checkout;
      if (args[0] === "cat-file") {
        const commit = state.commits.get(args[2]);
        if (!commit) throw new Error("Object not available locally");
        return commitText(commit);
      }
      if (args[0] === "merge-base") {
        assert.deepEqual(args, [
          "merge-base",
          "--is-ancestor",
          sourceBase,
          staging,
        ]);
        return "";
      }
      if (args[0] === "merge-tree") {
        if (state.conflict) throw new Error("Merge conflict; git exit 1");
        assert.ok(
          (args[2] === base && args[3] === staging) ||
            (args[2] === sourceBase && args[3] === feature),
        );
        return tree;
      }
      throw new Error("Unexpected Git call");
    },
    async api(url) {
      state.calls.push(url);
      if (url.includes(`/commits/${checkout}/pulls?`))
        return state.associatedMain;
      if (url.includes(`/commits/${staging}/pulls?`))
        return state.associatedStaging;
      if (url.endsWith("/pulls/20")) return state.promotion;
      if (url.endsWith("/pulls/10")) return state.sourcePr;
      if (url.includes("/workflows/ci.yml/runs?event=push"))
        return {
          workflow_runs: state.pushRuns,
          total_count: state.pushRuns.length,
        };
      if (url.includes("/workflows/ci.yml/runs?event=pull_request"))
        return {
          workflow_runs: state.prRuns,
          total_count: state.prRuns.length,
        };
      if (url.includes("/runs/200/jobs?"))
        return { jobs: state.pushJobs, total_count: state.pushJobs.length };
      if (url.includes("/runs/100/jobs?"))
        return { jobs: state.prJobs, total_count: state.prJobs.length };
      if (url.includes("/runs/200/artifacts?"))
        return {
          artifacts: state.pushArtifacts,
          total_count: state.pushArtifacts.length,
        };
      if (url.includes("/runs/100/artifacts?"))
        return {
          artifacts: state.prArtifacts,
          total_count: state.prArtifacts.length,
        };
      const commit = url.match(/\/git\/commits\/([a-f0-9]{40})$/)?.[1];
      if (commit && state.apiCommits.has(commit))
        return state.apiCommits.get(commit);
      throw new Error(`Unexpected API request: ${url}`);
    },
    async loadPlan(id) {
      state.calls.push(`load:${id}`);
      if (id === 2001) return state.pushPlan;
      if (id === 1001) return state.prPlan;
      throw new Error("Unknown plan");
    },
  };
  return state;
}

for (const eventName of ["pull_request", "push"]) {
  for (const source of ["push", "pull_request"]) {
    test(`${eventName} main promotion reuses exact completed full staging ${source} proof`, async () => {
      const f = fixture({ eventName, source });
      assert.deepEqual(await verifyMainPromotion(f.input), {
        run_id: source === "push" ? 200 : 100,
        commit: f.staging,
        tree: f.tree,
        event: source,
        ...(source === "pull_request" ? { pr_number: 10 } : {}),
      });
      assert.ok(
        f.calls.filter(
          (call) => typeof call === "string" && call.startsWith("/repos/"),
        ).length <= 12,
      );
      if (source === "push")
        assert.ok(
          !f.calls.some(
            (call) => typeof call === "string" && call.endsWith("/pulls/10"),
          ),
        );
    });
  }
}

test("open PRs can use actual Git identity before GitHub populates merge metadata", async () => {
  for (const source of ["push", "pull_request"]) {
    for (const missing of [null, undefined]) {
      const f = fixture({ source });
      if (missing === null) f.promotion.merge_commit_sha = null;
      else delete f.promotion.merge_commit_sha;
      assert.equal(
        (await verifyMainPromotion(f.input)).run_id,
        source === "push" ? 200 : 100,
      );
      f.commits.get(f.checkout).parents.reverse();
      assert.equal(
        await verifyMainPromotion(f.input),
        false,
        "actual parents remain mandatory",
      );
      f.commits.get(f.checkout).parents.reverse();
      f.conflict = true;
      assert.equal(
        await verifyMainPromotion(f.input),
        false,
        "clean merge reconstruction remains mandatory",
      );
    }
  }
});

test("pending staging push can use an independently completed source PR immediately", async () => {
  for (const status of ["queued", "in_progress"]) {
    const f = fixture();
    Object.assign(f.pushRun, { status, conclusion: null });
    f.pushJobs = [];
    assert.equal((await verifyMainPromotion(f.input)).run_id, 100);
  }
});

test("actual planner full outputs are reusable without legacy hotfix fields", async () => {
  for (const source of ["push", "pull_request"]) {
    const f = fixture({ source });
    const key = source === "push" ? "pushPlan" : "prPlan";
    const evidence = f[key].evidence;
    f[key] = { ...planCi({ eventName: "workflow_dispatch" }), evidence };
    assert.equal(f[key].mode, "full");
    assert.equal((await verifyMainPromotion(f.input)).event, source);
  }
});

test("newest failed or pending source attempt never falls through to an older green run", async () => {
  for (const source of ["push", "pull_request"]) {
    for (const state of [
      "failure",
      "cancelled",
      "timed_out",
      "skipped",
      "action_required",
      "in_progress",
    ]) {
      const f = fixture({ source });
      const latest = source === "push" ? f.pushRun : f.prRun;
      const older = { ...latest, id: latest.id - 1 };
      latest.conclusion = state === "in_progress" ? null : state;
      latest.status = state === "in_progress" ? "in_progress" : "completed";
      if (source === "push") {
        f.pushRuns.push(older);
        // Pending push is allowed to use another identity, but not its older push run.
        f.prRuns = [];
      } else f.prRuns.push(older);
      assert.equal(
        await verifyMainPromotion(f.input),
        false,
        `${source}: ${state}`,
      );
      assert.ok(
        !f.calls.some(
          (call) =>
            typeof call === "string" && call.includes(`/runs/${older.id}/`),
        ),
        "must not query an older green identity after selecting the newest attempt",
      );
    }
  }
});

test("a known foreground or shard failure blocks PR fallback while the staging push is running", async () => {
  for (const name of [...names, "Test plan", "Browser shard 3/4"]) {
    const f = fixture();
    Object.assign(f.pushRun, { status: "in_progress", conclusion: null });
    f.pushJobs.find((job) => job.name === name).conclusion = "failure";
    assert.equal(await verifyMainPromotion(f.input), false, name);
  }
});

test("an older run manually rerun later cannot be hidden by a newer-ID green run", async () => {
  for (const source of ["push", "pull_request"]) {
    const f = fixture({ source });
    const run = source === "push" ? f.pushRun : f.prRun;
    const rerun = {
      ...run,
      id: run.id - 1,
      conclusion: "failure",
      updated_at: "2026-12-18T13:00:00Z",
      run_started_at: "2026-12-18T12:55:00Z",
    };
    (source === "push" ? f.pushRuns : f.prRuns).push(rerun);
    assert.equal(await verifyMainPromotion(f.input), false, source);
    assert.ok(
      !f.calls.some(
        (call) => typeof call === "string" && call.startsWith("load:"),
      ),
      "newer-ID green artifacts must not be consulted after the newer failing execution",
    );
  }
});

test("all foreground checks and each of four actual browser shards must pass", async () => {
  for (const name of [
    ...names,
    "Test plan",
    "Browser shard 1/4",
    "Browser shard 2/4",
    "Browser shard 3/4",
    "Browser shard 4/4",
    "Branch policy",
  ]) {
    for (const mutation of ["skipped", "missing", "duplicate", "in_progress"]) {
      const f = fixture({ source: "pull_request" });
      const index = f.prJobs.findIndex((job) => job.name === name);
      if (mutation === "missing") f.prJobs.splice(index, 1);
      else if (mutation === "duplicate") f.prJobs.push({ ...f.prJobs[index] });
      else if (mutation === "in_progress") f.prJobs[index].status = mutation;
      else f.prJobs[index].conclusion = mutation;
      assert.equal(
        await verifyMainPromotion(f.input),
        false,
        `${name}: ${mutation}`,
      );
    }
  }
});

test("smoke, targeted, hotfix, incomplete registry and incomplete full plans never qualify", async () => {
  const mutations = [
    (p) => {
      p.mode = "targeted";
    },
    (p) => {
      p.mode = "hotfix";
    },
    (p) => {
      p.mode = "postmerge-smoke";
    },
    (p) => {
      p.mode = "main-smoke";
    },
    (p) => {
      p.files.pop();
    },
    (p) => {
      p.files[1] = p.files[0];
    },
    (p) => {
      p.files.push("unknown.spec.ts");
    },
    (p) => {
      p.total_shards = 3;
    },
    (p) => {
      p.shards = [1, 2, 3];
    },
    (p) => {
      p.shards = [1, 2, 3, 3];
    },
    (p) => {
      p.backend_smoke = true;
    },
    (p) => {
      p.container_required = false;
    },
    (p) => {
      p.background_full = true;
    },
    (p) => {
      p.reuse_staging = true;
    },
    (p) => {
      p.source_run_id = 55;
    },
  ];
  for (const mutate of mutations) {
    const f = fixture({ source: "pull_request" });
    mutate(f.prPlan);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
});

test("expired, missing, duplicated, oversized and foreign artifacts are not reusable", async () => {
  for (const name of ["ci-test-plan", "ci-frontend-build"]) {
    for (const mutation of [
      "expired",
      "missing",
      "duplicate",
      "oversized",
      "foreign",
      "invalid_size",
    ]) {
      const f = fixture({ source: "pull_request" });
      const index = f.prArtifacts.findIndex(
        (artifact) => artifact.name === name,
      );
      if (mutation === "expired") f.prArtifacts[index].expired = true;
      if (mutation === "missing") f.prArtifacts.splice(index, 1);
      if (mutation === "duplicate")
        f.prArtifacts.push({ ...f.prArtifacts[index] });
      if (mutation === "oversized")
        f.prArtifacts[index].size_in_bytes = 1024 * 1024 * 1024;
      if (mutation === "foreign") f.prArtifacts[index].workflow_run.id = 99;
      if (mutation === "invalid_size") f.prArtifacts[index].size_in_bytes = -1;
      assert.equal(
        await verifyMainPromotion(f.input),
        false,
        `${name}: ${mutation}`,
      );
    }
  }
});

test("immutable evidence binds event, repository, PR, source, baseline, tree and actual parents", async () => {
  for (const mutate of [
    (p) => {
      delete p.evidence;
    },
    (p) => {
      p.evidence.event_name = "push";
    },
    (p) => {
      p.evidence.repository = "foreign/kps";
    },
    (p) => {
      p.evidence.pr_number = 11;
    },
    (p) => {
      p.evidence.base_sha = hash("a");
    },
    (p) => {
      p.evidence.head_sha = hash("a");
    },
    (p) => {
      p.evidence.tested_tree = hash("a");
    },
    (p) => {
      p.evidence.parents.reverse();
    },
    (p) => {
      p.evidence.parents.pop();
    },
    (p) => {
      p.evidence.tested_commit = "--unsafe";
    },
    (p) => {
      p.evidence.tested_commit = hash("a");
    },
  ]) {
    const f = fixture({ source: "pull_request" });
    mutate(f.prPlan);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
  const push = fixture();
  push.pushPlan.evidence.tested_commit = push.tested;
  push.prRuns = [];
  assert.equal(await verifyMainPromotion(push.input), false);
});

test("a closed PR synthetic merge can be checked through immutable Git commit metadata", async () => {
  const f = fixture({ source: "pull_request" });
  f.commits.delete(f.tested);
  assert.equal((await verifyMainPromotion(f.input)).run_id, 100);
  assert.ok(
    f.calls.some(
      (call) =>
        typeof call === "string" && call.endsWith(`/git/commits/${f.tested}`),
    ),
  );
  for (const mutate of [
    (f) => {
      f.apiCommits.get(f.tested).sha = f.base;
    },
    (f) => {
      f.apiCommits.get(f.tested).tree.sha = f.otherTree;
    },
    (f) => {
      f.apiCommits.get(f.tested).parents.pop();
    },
    (f) => {
      f.apiCommits.clear();
    },
  ]) {
    const bad = fixture({ source: "pull_request" });
    bad.commits.delete(bad.tested);
    mutate(bad);
    assert.equal(await verifyMainPromotion(bad.input), false);
  }
});

test("PR promotion rejects other routes, source forks, invalid merge identity and mismatching checkout", async () => {
  for (const mutate of [
    (f) => {
      f.promotion.base.ref = "staging";
    },
    (f) => {
      f.promotion.head.ref = "feature/report";
    },
    (f) => {
      f.promotion.head.repo.full_name = "fork/kps";
    },
    (f) => {
      f.promotion.base.repo.full_name = "foreign/kps";
    },
    (f) => {
      f.promotion.merge_commit_sha = f.base;
    },
    (f) => {
      f.promotion.state = "closed";
    },
    (f) => {
      f.input.checkedOutSha = f.base;
    },
    (f) => {
      f.input.event.number = 21;
    },
    (f) => {
      f.commits.get(f.checkout).parents.reverse();
    },
    (f) => {
      const original = f.input.git;
      f.input.git = (args) =>
        args[0] === "rev-parse" ? f.base : original(args);
    },
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
});

test("unknown, direct, forced, multi-commit and unrelated main pushes retain full CI", async () => {
  for (const mutate of [
    (f) => {
      f.input.event.forced = true;
    },
    (f) => {
      f.input.event.created = true;
    },
    (f) => {
      f.input.event.deleted = true;
    },
    (f) => {
      f.input.event.ref = "refs/heads/staging";
    },
    (f) => {
      f.input.event.before = "0".repeat(40);
    },
    (f) => {
      f.input.event.after = f.base;
    },
    (f) => {
      f.input.event.before = f.sourceBase;
    },
    (f) => {
      f.associatedMain = [];
    },
    (f) => {
      f.associatedMain.push({ ...f.promotion });
    },
    (f) => {
      f.promotion.merged = false;
    },
    (f) => {
      f.promotion.head.ref = "hotfix/report";
    },
    (f) => {
      f.promotion.head.repo.full_name = "fork/kps";
    },
  ]) {
    const f = fixture({ eventName: "push" });
    mutate(f);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
});

test("additional main contents and conflicting promotion merges never reuse staging proof", async () => {
  for (const mutate of [
    (f) => {
      f.commits.get(f.checkout).tree = f.otherTree;
    },
    (f) => {
      f.commits.get(f.staging).tree = f.otherTree;
    },
    (f) => {
      f.conflict = true;
    },
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(await verifyMainPromotion(f.input), false);
  }
});

test("source PR changed head, fork, unmerged association or different integration is insufficient", async () => {
  for (const mutate of [
    (f) => {
      f.sourcePr.head.sha = hash("a");
    },
    (f) => {
      f.sourcePr.head.repo.full_name = "fork/kps";
    },
    (f) => {
      f.sourcePr.base.ref = "main";
    },
    (f) => {
      f.sourcePr.merge_commit_sha = f.base;
    },
    (f) => {
      f.sourcePr.merged = false;
    },
    (f) => {
      f.sourcePr.state = "open";
    },
    (f) => {
      f.associatedStaging = [];
    },
    (f) => {
      f.associatedStaging.push({ ...f.sourcePr });
    },
    (f) => {
      f.commits.get(f.staging).parents[0] = hash("a");
    },
  ]) {
    const f = fixture({ source: "pull_request" });
    mutate(f);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
});

test("foreign workflow identities, partial job/artifact pages and API failures retain full CI", async () => {
  for (const mutate of [
    (f) => {
      f.prRun.updated_at = "invalid";
    },
    (f) => {
      delete f.prRun.updated_at;
    },
    (f) => {
      f.prRun.path = ".github/workflows/other.yml";
    },
    (f) => {
      f.prRun.head_repository.full_name = "fork/kps";
    },
    (f) => {
      f.prRun.repository.full_name = "foreign/kps";
    },
    (f) => {
      f.prRun.head_sha = f.base;
    },
    (f) => {
      f.prRun.head_branch = "different";
    },
    (f) => {
      f.input.api = async () => {
        throw new Error("Denied");
      };
    },
    (f) => {
      f.input.loadPlan = async () => {
        throw new Error("Expired");
      };
    },
    (f) => {
      const api = f.input.api;
      f.input.api = async (url) =>
        url.includes("/jobs?")
          ? { jobs: f.prJobs, total_count: 101 }
          : api(url);
    },
    (f) => {
      const api = f.input.api;
      f.input.api = async (url) =>
        url.includes("/workflows/ci.yml/runs?")
          ? { workflow_runs: [f.prRun], total_count: 11 }
          : api(url);
    },
    (f) => {
      const api = f.input.api;
      f.input.api = async (url) =>
        url.includes("/artifacts?")
          ? { artifacts: f.prArtifacts, total_count: 3 }
          : api(url);
    },
  ]) {
    const f = fixture({ source: "pull_request" });
    mutate(f);
    assert.equal(await verifyMainPromotion(f.input), false, String(mutate));
  }
});

function realTopology(t) {
  const cwd = mkdtempSync(path.join(os.tmpdir(), "kps-promotion-"));
  t.after(() => rmSync(cwd, { recursive: true, force: true }));
  const git = (args) => {
    const result = spawnSync(
      "git",
      [
        "-c",
        "user.name=CI Test",
        "-c",
        "user.email=ci@example.test",
        "-c",
        "commit.gpgsign=false",
        ...args,
      ],
      { cwd, encoding: "utf8", shell: false },
    );
    if (result.status !== 0)
      throw new Error(`Git fixture failed: ${result.stderr}`);
    return result.stdout.trim();
  };
  git(["init", "--quiet"]);
  writeFileSync(path.join(cwd, "common.txt"), "base\n");
  git(["add", "."]);
  git(["commit", "--quiet", "-m", "base"]);
  const base = git(["rev-parse", "HEAD"]);
  git(["checkout", "--quiet", "-b", "feature/report"]);
  writeFileSync(path.join(cwd, "common.txt"), "staging change\n");
  git(["add", "."]);
  git(["commit", "--quiet", "-m", "feature"]);
  const feature = git(["rev-parse", "HEAD"]);
  git(["checkout", "--quiet", "-b", "staging", base]);
  git(["merge", "--quiet", "--no-ff", feature, "-m", "Merge source PR"]);
  const staging = git(["rev-parse", "HEAD"]),
    tree = git(["rev-parse", "HEAD^{tree}"]);
  const tested = git([
    "commit-tree",
    tree,
    "-p",
    base,
    "-p",
    feature,
    "-m",
    "Synthetic staging CI",
  ]);
  const checkout = git([
    "commit-tree",
    tree,
    "-p",
    base,
    "-p",
    staging,
    "-m",
    "Synthetic main CI",
  ]);
  git(["checkout", "--quiet", "--detach", checkout]);
  return {
    cwd,
    git,
    base,
    sourceBase: base,
    feature,
    staging,
    tree,
    tested,
    checkout,
  };
}

test("real Git merge topology binds both source and promotion merges without trusting commit messages", async (t) => {
  const real = realTopology(t);
  const f = fixture({ source: "pull_request", topology: real });
  f.input.git = real.git;
  assert.equal((await verifyMainPromotion(f.input)).run_id, 100);
  // Simulate a conflict-resolved main merge that happens to retain staging's tree.
  real.git(["checkout", "--quiet", "-b", "main-conflict", real.base]);
  writeFileSync(
    path.join(real.cwd, "common.txt"),
    "main-only conflicting change\n",
  );
  real.git(["add", "."]);
  real.git(["commit", "--quiet", "-m", "Main diverged"]);
  const divergent = real.git(["rev-parse", "HEAD"]);
  const resolved = real.git([
    "commit-tree",
    real.tree,
    "-p",
    divergent,
    "-p",
    real.staging,
    "-m",
    "Conflict resolved using staging",
  ]);
  real.git(["checkout", "--quiet", "--detach", resolved]);
  const conflict = fixture({
    source: "pull_request",
    topology: { ...real, base: divergent, checkout: resolved },
  });
  conflict.input.git = real.git;
  assert.equal(await verifyMainPromotion(conflict.input), false);
});

test("CLI emits conservative single-line proof outputs without credentials or network", (t) => {
  const cwd = mkdtempSync(path.join(os.tmpdir(), "kps-promotion-cli-"));
  t.after(() => rmSync(cwd, { recursive: true, force: true }));
  const output = path.join(cwd, "output.txt");
  const script = fileURLToPath(
    new URL("../tools/ci/verify-merge.mjs", import.meta.url),
  );
  const result = spawnSync(process.execPath, [script], {
    cwd,
    encoding: "utf8",
    env: {
      ...process.env,
      GH_TOKEN: "",
      GITHUB_EVENT_NAME: "pull_request",
      GITHUB_OUTPUT: output,
    },
  });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(
    readFileSync(output, "utf8"),
    "verified_staging=false\nstaging_proof=null\n",
  );
});

function archive(name, contents, method = 8) {
  const program =
    "import io,sys,zipfile\nf=io.BytesIO()\nwith zipfile.ZipFile(f,'w',int(sys.argv[2])) as z: z.writestr(sys.argv[1],sys.stdin.buffer.read())\nsys.stdout.buffer.write(f.getvalue())";
  const result = spawnSync(
    process.platform === "win32" ? "python" : "python3",
    ["-c", program, name, String(method)],
    { input: Buffer.from(contents) },
  );
  assert.equal(result.status, 0);
  return result.stdout;
}

test("plan ZIP parsing supports stored/compressed JSON and rejects traversal, oversized or invalid data", () => {
  for (const method of [0, 8])
    assert.deepEqual(
      decodePlanArchive(archive("plan.json", '{"mode":"full"}', method)),
      { mode: "full" },
    );
  assert.throws(() => decodePlanArchive(archive("../plan.json", "{}")));
  assert.throws(() =>
    decodePlanArchive(archive("plan.json", "x".repeat(70000))),
  );
  assert.throws(() => decodePlanArchive(archive("plan.json", "not JSON")));
  assert.throws(() => decodePlanArchive(Buffer.from("invalid zip")));
  assert.throws(() => decodePlanArchive(Buffer.alloc(131073)));
});
