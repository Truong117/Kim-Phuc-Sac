import { appendFileSync, readFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";

const sha = (value) =>
  typeof value === "string" &&
  /^[a-f0-9]{40}$/i.test(value) &&
  !/^0+$/.test(value);
const required = [
  "Branch policy",
  "Frontend checks",
  "Frontend browser tests",
  "Frontend",
  "Backend",
  "Backend container build",
];

/** Reuse only evidence for this exact source, baseline and integrated tree. */
export async function verifyMerge({ event, repository, api, git, loadPlan }) {
  try {
    if (
      !event ||
      event.forced ||
      event.created ||
      event.deleted ||
      !sha(event.before) ||
      !sha(event.after) ||
      !/^[\w.-]+\/[\w.-]+$/.test(repository ?? "")
    )
      return false;
    const branch = event.ref?.match(/^refs\/heads\/(staging|main)$/)?.[1];
    if (!branch || git(["rev-parse", `${event.after}^1`]) !== event.before)
      return false;
    const prefix = `/repos/${repository}`;
    const associated = await api(
      `${prefix}/commits/${event.after}/pulls?per_page=100`,
    );
    if (!Array.isArray(associated)) return false;
    const matching = associated.filter(
      (pr) => pr.merge_commit_sha === event.after && pr.base?.ref === branch,
    );
    if (matching.length !== 1 || !Number.isSafeInteger(matching[0].number))
      return false;
    const pr = await api(`${prefix}/pulls/${matching[0].number}`);
    if (
      pr.merged !== true ||
      pr.state !== "closed" ||
      pr.merge_commit_sha !== event.after ||
      pr.base?.ref !== branch ||
      pr.base?.repo?.full_name !== repository ||
      pr.head?.repo?.full_name !== repository ||
      !sha(pr.head?.sha)
    )
      return false;
    const expected = git([
      "merge-tree",
      "--write-tree",
      event.before,
      pr.head.sha,
    ]).split("\n")[0];
    if (
      !sha(expected) ||
      expected !== git(["rev-parse", `${event.after}^{tree}`])
    )
      return false;
    const response = await api(
      `${prefix}/actions/workflows/ci.yml/runs?event=pull_request&head_sha=${pr.head.sha}&per_page=10`,
    );
    const runs = response?.workflow_runs;
    if (!Array.isArray(runs)) return false;
    const candidates = runs.filter(
      (run) =>
        run.event === "pull_request" &&
        run.head_sha === pr.head.sha &&
        run.repository?.full_name === repository &&
        run.head_repository?.full_name === repository &&
        run.path?.split("@")[0] === ".github/workflows/ci.yml",
    );
    const run = candidates.sort((a, b) => b.id - a.id)[0];
    if (
      !Number.isSafeInteger(run?.id) ||
      [
        "failure",
        "cancelled",
        "timed_out",
        "action_required",
        "stale",
      ].includes(run.conclusion)
    )
      return false;
    const result = await api(
      `${prefix}/actions/runs/${run.id}/jobs?filter=latest&per_page=100`,
    );
    if (!Array.isArray(result?.jobs) || result.total_count > 100) return false;
    const passed = required.every((name) => {
      const jobs = result.jobs.filter((job) => job.name === name);
      return (
        jobs.length === 1 &&
        jobs[0].status === "completed" &&
        jobs[0].conclusion === "success"
      );
    });
    if (!passed || typeof loadPlan !== "function") return false;
    const artifacts = await api(
      `${prefix}/actions/runs/${run.id}/artifacts?name=ci-test-plan&per_page=100`,
    );
    const plans = artifacts?.artifacts?.filter(
      (artifact) =>
        artifact.name === "ci-test-plan" && artifact.expired === false,
    );
    if (
      !Array.isArray(plans) ||
      plans.length !== 1 ||
      !Number.isSafeInteger(plans[0].id) ||
      !Number.isSafeInteger(plans[0].size_in_bytes) ||
      plans[0].size_in_bytes > 131072
    )
      return false;
    const plan = await loadPlan(plans[0].id);
    const proof = plan?.evidence;
    return (
      ["full", "targeted", "hotfix"].includes(plan?.mode) &&
      proof?.event_name === "pull_request" &&
      proof.repository === repository &&
      proof.pr_number === pr.number &&
      proof.base_sha === event.before &&
      proof.head_sha === pr.head.sha &&
      sha(proof.tested_commit) &&
      proof.tested_tree === expected &&
      Array.isArray(proof.parents) &&
      proof.parents.length === 2 &&
      proof.parents[0] === event.before &&
      proof.parents[1] === pr.head.sha
    );
  } catch {
    // Missing API permissions, old metadata, conflicts and Git failures all run full CI.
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

async function main() {
  let verified = false;
  if (process.env.GITHUB_EVENT_NAME === "push") {
    try {
      const event = JSON.parse(
        readFileSync(process.env.GITHUB_EVENT_PATH, "utf8"),
      );
      const token = process.env.GH_TOKEN;
      if (token) {
        verified = await verifyMerge({
          event,
          repository: process.env.GITHUB_REPOSITORY,
          git(args) {
            const result = spawnSync("git", args, {
              encoding: "utf8",
              timeout: 15_000,
            });
            if (result.status !== 0) throw new Error("Cannot verify Git tree");
            return result.stdout.trim();
          },
          async api(path) {
            const result = await fetch(`https://api.github.com${path}`, {
              headers: {
                Authorization: `Bearer ${token}`,
                Accept: "application/vnd.github+json",
                "X-GitHub-Api-Version": "2022-11-28",
              },
              signal: AbortSignal.timeout(10_000),
              redirect: "error",
            });
            if (!result.ok) throw new Error("Cannot verify CI evidence");
            return result.json();
          },
          async loadPlan(id) {
            const archiveResponse = await fetch(
              `https://api.github.com/repos/${process.env.GITHUB_REPOSITORY}/actions/artifacts/${id}/zip`,
              {
                headers: {
                  Authorization: `Bearer ${token}`,
                  Accept: "application/vnd.github+json",
                },
                signal: AbortSignal.timeout(10_000),
                redirect: "manual",
              },
            );
            let response = archiveResponse;
            if (response.status === 302) {
              const location = new URL(response.headers.get("location"));
              if (
                location.protocol !== "https:" ||
                location.username ||
                location.password
              )
                throw new Error("Invalid artifact URL");
              // The signed download URL needs no GitHub credential.
              response = await fetch(location, {
                signal: AbortSignal.timeout(10_000),
                redirect: "error",
              });
            }
            if (!response.ok) throw new Error("Cannot read CI plan");
            return decodePlanArchive(Buffer.from(await response.arrayBuffer()));
          },
        });
      }
    } catch {
      /* Conservative full fallback. Never log token, event or API response. */
    }
  }
  if (process.env.GITHUB_OUTPUT)
    appendFileSync(process.env.GITHUB_OUTPUT, `verified_merge=${verified}\n`);
  console.log(
    verified
      ? "Exact merge and successful foreground checks verified: post-merge smoke is allowed."
      : "No complete proof of a tested merge: retain full CI for this push.",
  );
}

if (
  process.argv[1] &&
  import.meta.url === pathToFileURL(resolve(process.argv[1])).href
)
  await main();
