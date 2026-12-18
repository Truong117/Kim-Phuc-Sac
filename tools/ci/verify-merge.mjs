import { appendFileSync, readFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { browserSpecs } from "./browser-suites.mjs";

const sha = (value) =>
  typeof value === "string" &&
  /^[a-f0-9]{40}$/i.test(value) &&
  !/^0+$/.test(value);
const positiveId = (value) => Number.isSafeInteger(value) && value > 0;
const foreground = [
  "Test plan",
  "Frontend checks",
  "Frontend browser tests",
  "Frontend",
  "Backend",
  "Backend container build",
];
const shardNames = [1, 2, 3, 4].map((index) => `Browser shard ${index}/4`);
const sameArray = (left, right) =>
  Array.isArray(left) &&
  left.length === right.length &&
  left.every((value, index) => value === right[index]);

function parseCommit(commit) {
  const headers = commit.split(/\r?\n\r?\n/, 1)[0];
  const tree = /^tree ([a-f0-9]{40})$/m.exec(headers)?.[1];
  const parents = [...headers.matchAll(/^parent ([a-f0-9]{40})$/gm)].map(
    (match) => match[1],
  );
  if (!sha(tree) || parents.some((parent) => !sha(parent)))
    throw new Error("Invalid commit headers");
  return { tree, parents };
}

function completeList(response, key) {
  return (
    response &&
    Array.isArray(response[key]) &&
    Number.isSafeInteger(response.total_count) &&
    response.total_count >= 0 &&
    response.total_count <= 100 &&
    response[key].length === response.total_count
  );
}

function sameRepositoryPr(pr, repository, base, head) {
  return (
    positiveId(pr?.number) &&
    pr.base?.ref === base &&
    (head === undefined || pr.head?.ref === head) &&
    typeof pr.head?.ref === "string" &&
    pr.head.ref.length > 0 &&
    pr.base?.repo?.full_name === repository &&
    pr.head?.repo?.full_name === repository &&
    sha(pr.base?.sha) &&
    sha(pr.head?.sha)
  );
}

function newestRun(response, repository, event, commit, branch) {
  if (!completeList(response, "workflow_runs") || response.total_count > 10)
    throw new Error("Invalid workflow runs");
  const candidates = response.workflow_runs.filter(
    (run) =>
      run.event === event &&
      run.head_sha === commit &&
      run.head_branch === branch &&
      run.repository?.full_name === repository &&
      run.head_repository?.full_name === repository &&
      run.path?.split("@")[0] === ".github/workflows/ci.yml",
  );
  const freshness = (run) => {
    if (!positiveId(run.id) || typeof run.updated_at !== "string")
      throw new Error("Incomplete run execution identity");
    const times = [run.updated_at, run.run_started_at, run.created_at]
      .filter((value) => value !== undefined && value !== null)
      .map((value) => (typeof value === "string" ? Date.parse(value) : NaN));
    if (times.some((value) => !Number.isFinite(value)))
      throw new Error("Invalid run execution timestamp");
    return Math.max(...times);
  };
  const dated = candidates.map((run) => ({ run, time: freshness(run) }));
  if (new Set(candidates.map((run) => run.id)).size !== candidates.length)
    throw new Error("Duplicate workflow runs");
  return dated.sort(
    (left, right) => right.time - left.time || right.run.id - left.run.id,
  )[0]?.run;
}

function fullPlan(plan) {
  return (
    plan?.mode === "full" &&
    plan.backend_smoke === false &&
    plan.container_required === true &&
    (plan.background_full === undefined || plan.background_full === false) &&
    (plan.reuse_staging === undefined || plan.reuse_staging === false) &&
    (plan.source_run_id === undefined || plan.source_run_id === null) &&
    plan.total_shards === 4 &&
    sameArray(plan.shards, [1, 2, 3, 4]) &&
    Array.isArray(plan.files) &&
    plan.files.length === browserSpecs.length &&
    new Set(plan.files).size === browserSpecs.length &&
    browserSpecs.every((file) => plan.files.includes(file))
  );
}

/** Reuse only a completed full staging run that tested exactly the promoted contents. */
export async function verifyMainPromotion({
  eventName,
  event,
  repository,
  checkedOutSha,
  api,
  git,
  loadPlan,
}) {
  try {
    if (
      !event ||
      Array.isArray(event) ||
      !/^[\w.-]+\/[\w.-]+$/.test(repository ?? "") ||
      !sha(checkedOutSha) ||
      typeof api !== "function" ||
      typeof git !== "function" ||
      typeof loadPlan !== "function"
    )
      return false;
    const prefix = `/repos/${repository}`;
    let calls = 0;
    const request = async (path) => {
      if (++calls > 12) throw new Error("CI proof request budget exceeded");
      return api(path);
    };
    const commits = new Map();
    const localCommit = (commit) => {
      if (!sha(commit)) throw new Error("Invalid commit identity");
      if (!commits.has(commit))
        commits.set(commit, parseCommit(git(["cat-file", "-p", commit])));
      return commits.get(commit);
    };
    const mergeTree = (base, head) => {
      // The git adapter must throw on a nonzero exit, including merge conflicts.
      const tree = git(["merge-tree", "--write-tree", base, head]).split(
        "\n",
      )[0];
      if (!sha(tree)) throw new Error("Invalid merge tree");
      return tree;
    };
    let base, staging, promotion;
    if (eventName === "pull_request") {
      promotion = event.pull_request;
      if (
        !sameRepositoryPr(promotion, repository, "main", "staging") ||
        promotion.state !== "open" ||
        (promotion.merge_commit_sha != null &&
          promotion.merge_commit_sha !== checkedOutSha) ||
        (event.number !== undefined && event.number !== promotion.number)
      )
        return false;
      base = promotion.base.sha;
      staging = promotion.head.sha;
    } else if (eventName === "push") {
      if (
        event.ref !== "refs/heads/main" ||
        event.forced ||
        event.created ||
        event.deleted ||
        !sha(event.before) ||
        event.after !== checkedOutSha ||
        (event.repository?.full_name &&
          event.repository.full_name !== repository)
      )
        return false;
      base = event.before;
    } else return false;
    if (git(["rev-parse", "HEAD"]) !== checkedOutSha) return false;
    const checkedOut = localCommit(checkedOutSha);
    if (eventName === "push") {
      if (checkedOut.parents[0] !== base || checkedOut.parents.length > 2)
        return false;
      const associated = await request(
        `${prefix}/commits/${checkedOutSha}/pulls?per_page=100`,
      );
      if (!Array.isArray(associated) || associated.length >= 100) return false;
      const matches = associated.filter(
        (pr) =>
          pr.merge_commit_sha === checkedOutSha &&
          pr.base?.ref === "main" &&
          pr.head?.ref === "staging",
      );
      if (matches.length !== 1 || !positiveId(matches[0].number)) return false;
      promotion = await request(`${prefix}/pulls/${matches[0].number}`);
      if (
        !sameRepositoryPr(promotion, repository, "main", "staging") ||
        promotion.number !== matches[0].number ||
        promotion.merged !== true ||
        promotion.state !== "closed" ||
        promotion.merge_commit_sha !== checkedOutSha
      )
        return false;
      staging = promotion.head.sha;
    }
    const staged = localCommit(staging);
    if (
      checkedOut.tree !== staged.tree ||
      mergeTree(base, staging) !== staged.tree ||
      (eventName === "pull_request" &&
        !sameArray(checkedOut.parents, [base, staging])) ||
      (eventName === "push" &&
        checkedOut.parents.length === 2 &&
        checkedOut.parents[1] !== staging)
    )
      return false;

    const jobsFor = async (run) => {
      const response = await request(
        `${prefix}/actions/runs/${run.id}/jobs?filter=latest&per_page=100`,
      );
      if (!completeList(response, "jobs"))
        throw new Error("Incomplete job evidence");
      return response.jobs;
    };
    const knownFailure = (jobs) =>
      jobs.some(
        (job) =>
          [...foreground, ...shardNames].includes(job.name) &&
          job.status === "completed" &&
          job.conclusion !== "success",
      );
    const successfulJobs = (jobs, sourceEvent) => {
      const names = [
        ...foreground,
        ...shardNames,
        ...(sourceEvent === "pull_request" ? ["Branch policy"] : []),
      ];
      return (
        names.every((name) => {
          const matches = jobs.filter((job) => job.name === name);
          return (
            matches.length === 1 &&
            matches[0].status === "completed" &&
            matches[0].conclusion === "success"
          );
        }) &&
        jobs.filter((job) => /^Browser shard /.test(job.name)).length === 4
      );
    };
    const commitMatches = async (commit, tree, parents) => {
      let actual;
      try {
        actual = localCommit(commit);
      } catch {
        // A closed PR's synthetic merge need not be reachable from fetched branch heads.
        const object = await request(`${prefix}/git/commits/${commit}`);
        if (object?.sha !== commit || !Array.isArray(object.parents))
          return false;
        actual = {
          tree: object.tree?.sha,
          parents: object.parents.map((parent) => parent.sha),
        };
      }
      return actual.tree === tree && sameArray(actual.parents, parents);
    };
    const proveRun = async (run, jobs, sourceEvent, sourcePr, sourceBase) => {
      if (
        run.status !== "completed" ||
        run.conclusion !== "success" ||
        !successfulJobs(jobs, sourceEvent)
      )
        return false;
      const artifacts = await request(
        `${prefix}/actions/runs/${run.id}/artifacts?per_page=100`,
      );
      if (!completeList(artifacts, "artifacts")) return false;
      const artifact = (name, maxSize) => {
        const matches = artifacts.artifacts.filter(
          (item) => item.name === name,
        );
        if (matches.length !== 1) return undefined;
        const item = matches[0];
        return positiveId(item.id) &&
          item.expired === false &&
          positiveId(item.size_in_bytes) &&
          item.size_in_bytes <= maxSize &&
          (!item.workflow_run || item.workflow_run.id === run.id)
          ? item
          : undefined;
      };
      const planArtifact = artifact("ci-test-plan", 131072);
      if (!planArtifact || !artifact("ci-frontend-build", 256 * 1024 * 1024))
        return false;
      const plan = await loadPlan(planArtifact.id);
      const proof = plan?.evidence;
      if (
        !fullPlan(plan) ||
        proof?.event_name !== sourceEvent ||
        proof.repository !== repository ||
        !sha(proof.tested_commit) ||
        proof.tested_tree !== staged.tree
      )
        return false;
      if (sourceEvent === "push") {
        if (
          proof.pr_number !== null ||
          proof.tested_commit !== staging ||
          proof.head_sha !== staging ||
          !sha(proof.base_sha) ||
          !sameArray(proof.parents, staged.parents)
        )
          return false;
        git(["merge-base", "--is-ancestor", proof.base_sha, staging]);
      } else if (
        proof.pr_number !== sourcePr.number ||
        proof.base_sha !== sourceBase ||
        proof.head_sha !== sourcePr.head.sha ||
        !sameArray(proof.parents, [sourceBase, sourcePr.head.sha])
      )
        return false;
      if (
        !(await commitMatches(
          proof.tested_commit,
          proof.tested_tree,
          proof.parents,
        ))
      )
        return false;
      return {
        run_id: run.id,
        commit: staging,
        tree: staged.tree,
        event: sourceEvent,
        ...(sourcePr ? { pr_number: sourcePr.number } : {}),
      };
    };

    // Select newest identity before checking status; never fall back to an older green attempt.
    const pushRun = newestRun(
      await request(
        `${prefix}/actions/workflows/ci.yml/runs?event=push&branch=staging&head_sha=${staging}&per_page=10`,
      ),
      repository,
      "push",
      staging,
      "staging",
    );
    if (pushRun) {
      if (pushRun.status === "completed" && pushRun.conclusion !== "success")
        return false;
      const jobs = await jobsFor(pushRun);
      if (knownFailure(jobs)) return false;
      const proof = await proveRun(pushRun, jobs, "push");
      if (proof) return proof;
    }

    // A completed feature PR run can prove staging immediately, while its push CI is pending.
    const associated = await request(
      `${prefix}/commits/${staging}/pulls?per_page=100`,
    );
    if (!Array.isArray(associated) || associated.length >= 100) return false;
    const matches = associated.filter(
      (pr) => pr.merge_commit_sha === staging && pr.base?.ref === "staging",
    );
    if (matches.length !== 1 || !positiveId(matches[0].number)) return false;
    const sourcePr = await request(`${prefix}/pulls/${matches[0].number}`);
    if (
      !sameRepositoryPr(sourcePr, repository, "staging") ||
      sourcePr.number !== matches[0].number ||
      sourcePr.merged !== true ||
      sourcePr.state !== "closed" ||
      sourcePr.merge_commit_sha !== staging ||
      staged.parents.length < 1 ||
      staged.parents.length > 2
    )
      return false;
    const sourceBase = staged.parents[0];
    if (
      (staged.parents.length === 2 &&
        staged.parents[1] !== sourcePr.head.sha) ||
      mergeTree(sourceBase, sourcePr.head.sha) !== staged.tree
    )
      return false;
    const sourceRun = newestRun(
      await request(
        `${prefix}/actions/workflows/ci.yml/runs?event=pull_request&head_sha=${sourcePr.head.sha}&per_page=10`,
      ),
      repository,
      "pull_request",
      sourcePr.head.sha,
      sourcePr.head.ref,
    );
    if (
      !sourceRun ||
      sourceRun.status !== "completed" ||
      sourceRun.conclusion !== "success"
    )
      return false;
    return await proveRun(
      sourceRun,
      await jobsFor(sourceRun),
      "pull_request",
      sourcePr,
      sourceBase,
    );
  } catch {
    // Unknown metadata, missing API access, expired artifacts and conflicts retain full CI.
    return false;
  }
}

/** Read a tiny known file; do not extract an archive into the working tree. */
export function decodePlanArchive(archive) {
  if (!Buffer.isBuffer(archive) || archive.length > 131072)
    throw new Error("Invalid plan archive");
  const program = [
    "import io,sys,zipfile",
    "with zipfile.ZipFile(io.BytesIO(sys.stdin.buffer.read())) as z:",
    " infos=z.infolist()",
    " if len(infos)!=1 or infos[0].filename!='plan.json' or infos[0].file_size>65536 or infos[0].compress_size>65536 or infos[0].flag_bits&1: raise ValueError('Invalid plan archive')",
    " sys.stdout.buffer.write(z.read(infos[0]))",
  ].join("\n");
  const result = spawnSync(
    process.platform === "win32" ? "python" : "python3",
    ["-c", program],
    {
      input: archive,
      encoding: "utf8",
      maxBuffer: 65536,
      timeout: 5000,
    },
  );
  if (result.status !== 0) throw new Error("Cannot read plan archive");
  return JSON.parse(result.stdout);
}

async function limitedArchive(response) {
  if (!response.ok || !response.body) throw new Error("Cannot read CI plan");
  const chunks = [];
  const reader = response.body.getReader();
  let length = 0;
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      length += value.length;
      if (length > 131072) throw new Error("Invalid plan archive size");
      chunks.push(Buffer.from(value));
    }
  } finally {
    await reader.cancel();
  }
  return Buffer.concat(chunks, length);
}

async function main() {
  let proof = false;
  try {
    const token = process.env.GH_TOKEN;
    if (
      token &&
      ["pull_request", "push"].includes(process.env.GITHUB_EVENT_NAME)
    ) {
      const event = JSON.parse(
        readFileSync(process.env.GITHUB_EVENT_PATH, "utf8"),
      );
      proof = await verifyMainPromotion({
        eventName: process.env.GITHUB_EVENT_NAME,
        event,
        repository: process.env.GITHUB_REPOSITORY,
        checkedOutSha: process.env.GITHUB_SHA,
        git(args) {
          const result = spawnSync("git", args, {
            encoding: "utf8",
            timeout: 15000,
            maxBuffer: 1024 * 1024,
          });
          if (result.status !== 0) throw new Error("Cannot verify Git tree");
          return result.stdout.trim();
        },
        async api(path) {
          const response = await fetch(`https://api.github.com${path}`, {
            headers: {
              Authorization: `Bearer ${token}`,
              Accept: "application/vnd.github+json",
              "X-GitHub-Api-Version": "2022-11-28",
            },
            signal: AbortSignal.timeout(10000),
            redirect: "error",
          });
          if (!response.ok) throw new Error("Cannot verify CI evidence");
          return response.json();
        },
        async loadPlan(id) {
          const archive = await fetch(
            `https://api.github.com/repos/${process.env.GITHUB_REPOSITORY}/actions/artifacts/${id}/zip`,
            {
              headers: {
                Authorization: `Bearer ${token}`,
                Accept: "application/vnd.github+json",
              },
              signal: AbortSignal.timeout(10000),
              redirect: "manual",
            },
          );
          let response = archive;
          if (response.status === 302) {
            const location = new URL(response.headers.get("location"));
            if (
              location.protocol !== "https:" ||
              location.username ||
              location.password
            )
              throw new Error("Invalid artifact URL");
            // A signed artifact URL receives no GitHub credential.
            response = await fetch(location, {
              signal: AbortSignal.timeout(10000),
              redirect: "error",
            });
          }
          return decodePlanArchive(await limitedArchive(response));
        },
      });
    }
  } catch {
    /* Never log tokens, events, signed URLs or provider responses. */
  }
  if (process.env.GITHUB_OUTPUT)
    appendFileSync(
      process.env.GITHUB_OUTPUT,
      `verified_staging=${Boolean(proof)}\nstaging_proof=${JSON.stringify(proof || null)}\n`,
    );
  console.log(
    proof
      ? "Exact promoted contents have completed full staging CI; main smoke is allowed."
      : "No complete full staging proof: retain full CI.",
  );
}

if (
  process.argv[1] &&
  import.meta.url === pathToFileURL(resolve(process.argv[1])).href
)
  await main();
