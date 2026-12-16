import assert from "node:assert/strict";
import test from "node:test";
import { spawnSync } from "node:child_process";
import { verifyMerge, decodePlanArchive } from "../tools/ci/verify-merge.mjs";

function fixture() {
  const before = "1".repeat(40),
    after = "2".repeat(40),
    head = "3".repeat(40),
    tree = "4".repeat(40);
  const repository = "example/kps";
  const event = { before, after, ref: "refs/heads/staging", forced: false };
  const pr = {
    number: 7,
    merged: true,
    state: "closed",
    merge_commit_sha: after,
    base: { ref: "staging", repo: { full_name: repository } },
    head: { sha: head, repo: { full_name: repository } },
  };
  const run = {
    id: 42,
    path: ".github/workflows/ci.yml",
    event: "pull_request",
    head_sha: head,
    repository: { full_name: repository },
    head_repository: { full_name: repository },
    conclusion: "success",
    pull_requests: [
      { number: 7, head: { sha: head }, base: { sha: before, ref: "staging" } },
    ],
  };
  const jobs = [
    "Branch policy",
    "Frontend checks",
    "Frontend browser tests",
    "Frontend",
    "Backend",
    "Backend container build",
  ].map((name) => ({ name, status: "completed", conclusion: "success" }));
  const calls = [];
  const artifact = {
    id: 88,
    name: "ci-test-plan",
    expired: false,
    size_in_bytes: 2048,
  };
  const plan = {
    mode: "targeted",
    evidence: {
      event_name: "pull_request",
      repository,
      pr_number: 7,
      base_sha: before,
      head_sha: head,
      tested_commit: after,
      tested_tree: tree,
      parents: [before, head],
    },
  };
  const input = {
    event,
    repository,
    async loadPlan(id) {
      assert.equal(id, 88);
      return plan;
    },
    git(args) {
      calls.push(args);
      if (args[0] === "merge-tree") return tree;
      return args[1].endsWith("^1") ? before : tree;
    },
    async api(path) {
      calls.push(path);
      if (path.includes("/commits/")) return [pr];
      if (path.endsWith("/pulls/7")) return pr;
      if (path.includes("/workflows/")) return { workflow_runs: [run] };
      if (path.includes("/jobs?")) return { jobs, total_count: jobs.length };
      if (path.includes("/artifacts?")) return { artifacts: [artifact] };
      throw new Error("Unexpected API request");
    },
  };
  return {
    input,
    event,
    pr,
    run,
    jobs,
    calls,
    before,
    after,
    head,
    tree,
    artifact,
    plan,
  };
}

test("postmerge reuse needs exact merge, baseline, source tree and every successful gate", async () => {
  const f = fixture();
  assert.equal(await verifyMerge(f.input), true);
  assert.ok(
    f.calls.some(
      (call) =>
        Array.isArray(call) &&
        call[0] === "merge-tree" &&
        call[2] === f.before &&
        call[3] === f.head,
    ),
  );
});

test("forced, initial, deleted and malformed pushes never reuse prior CI", async () => {
  for (const patch of [
    { forced: true },
    { created: true },
    { deleted: true },
    { before: "0".repeat(40) },
    { after: "--unsafe" },
    { ref: "refs/heads/other" },
  ]) {
    const f = fixture();
    Object.assign(f.event, patch);
    assert.equal(await verifyMerge(f.input), false, JSON.stringify(patch));
    assert.equal(f.calls.length, 0);
  }
});

test("a merge message, associated open PR or cross-repository PR is insufficient", async () => {
  for (const mutate of [
    (f) => (f.pr.merge_commit_sha = f.before),
    (f) => (f.pr.merged = false),
    (f) => (f.pr.state = "open"),
    (f) => (f.pr.base.ref = "main"),
    (f) => (f.pr.head.repo.full_name = "fork/kps"),
    (f) => (f.pr.base.repo.full_name = "other/kps"),
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(await verifyMerge(f.input), false);
  }
});

test("advanced baseline, different workflow, unverified source and foreign run require full CI", async () => {
  for (const mutate of [
    (f) => (f.plan.evidence.base_sha = f.after),
    (f) => (f.plan.evidence.head_sha = f.before),
    (f) => (f.run.path = ".github/workflows/other.yml"),
    (f) => (f.run.head_sha = f.before),
    (f) => (f.run.head_repository.full_name = "fork/kps"),
    (f) => (f.run.repository.full_name = "other/kps"),
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(await verifyMerge(f.input), false);
  }
});

test("changed integrated trees, intervening pushes and merge conflicts require full CI", async () => {
  for (const error of ["tree", "parent", "conflict"]) {
    const f = fixture(),
      original = f.input.git;
    f.input.git = (args) => {
      if (error === "conflict" && args[0] === "merge-tree")
        throw new Error("Conflict");
      if (error === "tree" && args[0] === "merge-tree") return f.head;
      if (error === "parent" && args[1]?.endsWith("^1")) return f.head;
      return original(args);
    };
    assert.equal(await verifyMerge(f.input), false);
  }
});

test("failed, skipped, duplicate or missing required gates cannot yield a fast push", async () => {
  for (const mutate of [
    (f) => (f.jobs[0].conclusion = "failure"),
    (f) => (f.jobs[1].conclusion = "skipped"),
    (f) => (f.jobs[2].status = "in_progress"),
    (f) => f.jobs.pop(),
    (f) => f.jobs.push({ ...f.jobs[0] }),
    (f) => (f.run.conclusion = "failure"),
    (f) => (f.run.conclusion = "cancelled"),
  ]) {
    const f = fixture();
    mutate(f);
    assert.equal(await verifyMerge(f.input), false);
  }
});

test("an explicitly opted-in hotfix may finish background regression after foreground gates", async () => {
  const f = fixture();
  f.run.conclusion = null;
  assert.equal(await verifyMerge(f.input), true);
});

test("metadata or API failures preserve the full fallback without throwing", async () => {
  const f = fixture();
  f.input.api = async () => {
    throw new Error("No API access");
  };
  assert.equal(await verifyMerge(f.input), false);
  f.input.repository = "unsafe/repo/../../token";
  assert.equal(await verifyMerge(f.input), false);
});

test("only the immutable tested checkout evidence can authorize merge reuse", async () => {
  const f = fixture();
  f.run.pull_requests[0].base.sha = f.after; // REST metadata may reflect a newer base.
  f.run.pull_requests = []; // GitHub may omit closed PR associations from a run.
  assert.equal(await verifyMerge(f.input), true);
  for (const mutate of [
    (f) => delete f.plan.evidence,
    (f) => (f.plan.evidence.tested_tree = f.head),
    (f) => (f.plan.evidence.parents = [f.before]),
    (f) => (f.plan.evidence.parents = [f.head, f.before]),
    (f) => (f.plan.evidence.pr_number = 8),
    (f) => (f.plan.evidence.event_name = "push"),
    (f) => (f.plan.evidence.repository = "other/kps"),
    (f) => (f.artifact.expired = true),
    (f) => (f.artifact.size_in_bytes = 200000),
    (f) =>
      (f.input.loadPlan = async () => {
        throw new Error("Expired download");
      }),
  ]) {
    const copy = fixture();
    mutate(copy);
    assert.equal(await verifyMerge(copy.input), false);
  }
});

function archive(name, contents, method = 8) {
  const code =
    "import io,sys,zipfile\nf=io.BytesIO()\nwith zipfile.ZipFile(f,'w',int(sys.argv[2])) as z: z.writestr(sys.argv[1],sys.stdin.buffer.read())\nsys.stdout.buffer.write(f.getvalue())";
  const result = spawnSync(
    process.platform === "win32" ? "python" : "python3",
    ["-c", code, name, String(method)],
    { input: Buffer.from(contents) },
  );
  assert.equal(result.status, 0);
  return result.stdout;
}

test("plan archives support stored and compressed JSON without extracting paths", () => {
  for (const method of [0, 8]) {
    assert.deepEqual(
      decodePlanArchive(archive("plan.json", '{"mode":"full"}', method)),
      { mode: "full" },
    );
  }
  assert.throws(() => decodePlanArchive(archive("../plan.json", "{}")));
  assert.throws(() =>
    decodePlanArchive(archive("plan.json", "x".repeat(70000))),
  );
  assert.throws(() => decodePlanArchive(archive("plan.json", "not JSON")));
  assert.throws(() => decodePlanArchive(Buffer.from("invalid zip")));
});
