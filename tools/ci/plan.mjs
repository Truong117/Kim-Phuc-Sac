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

const isSha = (value) =>
  typeof value === "string" &&
  /^[a-f0-9]{40}(?:[a-f0-9]{24})?$/i.test(value) &&
  !/^0+$/.test(value);
const isId = (value) => Number.isSafeInteger(value) && value > 0;
const isRepository = (value) =>
  typeof value === "string" && /^[\w.-]+\/[\w.-]+$/.test(value);
const branch = (value) =>
  typeof value === "string" ? value.replace(/^refs\/heads\//, "") : "";

function full(reason) {
  return {
    mode: "full",
    reason,
    files: [...browserSpecs],
    shards: [1, 2, 3, 4],
    total_shards: 4,
    container_required: true,
    backend_smoke: false,
    reuse_staging: false,
    source_run_id: null,
  };
}

function acceptedProof(proof) {
  if (
    !proof ||
    typeof proof !== "object" ||
    Array.isArray(proof) ||
    !isId(proof.run_id) ||
    !isSha(proof.commit) ||
    !isSha(proof.tree) ||
    !["push", "pull_request"].includes(proof.event) ||
    (proof.pr_number !== undefined && !isId(proof.pr_number))
  )
    return null;
  return Object.freeze({
    run_id: proof.run_id,
    commit: proof.commit,
    tree: proof.tree,
    event: proof.event,
    ...(proof.pr_number === undefined ? {} : { pr_number: proof.pr_number }),
  });
}

function validEvidence(evidence, eventName) {
  return (
    evidence &&
    evidence.event_name === eventName &&
    isRepository(evidence.repository) &&
    isSha(evidence.base_sha) &&
    isSha(evidence.head_sha) &&
    isSha(evidence.tested_commit) &&
    isSha(evidence.tested_tree) &&
    Array.isArray(evidence.parents) &&
    evidence.parents.every(isSha) &&
    (eventName === "pull_request"
      ? isId(evidence.pr_number)
      : evidence.tested_commit === evidence.head_sha)
  );
}

/** Staging always runs full CI. Only a verified exact staging promotion can reuse it on main. */
export function planCi(input) {
  if (!input || typeof input !== "object" || input.fallbackReason)
    return full("CI event or checkout evidence could not be verified");
  const { eventName, evidence } = input;
  if (eventName === "workflow_dispatch")
    return full("Manual runs execute the complete suite");
  const baseRef = branch(input.baseRef),
    headRef = branch(input.headRef);
  if (
    !["pull_request", "push"].includes(eventName) ||
    !["staging", "main"].includes(baseRef)
  )
    return full("Unsupported or malformed CI event");
  if (baseRef === "staging")
    return full("Staging always runs the complete suite");
  if (eventName === "pull_request") {
    if (input.sameRepo !== true || headRef !== "staging")
      return full("Main smoke requires a same-repository staging promotion");
  } else if (
    headRef !== "main" ||
    input.forced ||
    input.created ||
    input.deleted
  ) {
    return full("Main push identity or promotion could not be verified");
  }
  if (!validEvidence(evidence, eventName))
    return full("Promotion checkout evidence is incomplete");
  const proof = acceptedProof(input.stagingProof);
  if (input.verifiedStaging !== true || !proof)
    return full(
      "No verified successful full staging run matches this promotion",
    );
  if (
    proof.tree !== evidence.tested_tree ||
    (eventName === "pull_request" &&
      (proof.commit !== evidence.head_sha ||
        evidence.parents.length !== 2 ||
        evidence.parents[0] !== evidence.base_sha ||
        evidence.parents[1] !== evidence.head_sha))
  ) {
    return full("Staging proof does not match the tested promotion");
  }
  return {
    mode: "main-smoke",
    reason: "Exact successful full staging evidence matches this promotion",
    files: [criticalSmokeSpec],
    shards: [1],
    total_shards: 1,
    container_required: false,
    backend_smoke: true,
    reuse_staging: true,
    source_run_id: proof.run_id,
    staging_proof: proof,
  };
}

function git(args, cwd) {
  const command = spawnSync("git", args, {
    cwd,
    encoding: "utf8",
    shell: false,
    timeout: 15_000,
    maxBuffer: 1024 * 1024,
  });
  if (command.error || command.status !== 0)
    throw new Error("Git evidence unavailable");
  return command.stdout.trimEnd();
}

function knownCommit(value, cwd) {
  if (!isSha(value)) throw new Error("Invalid commit identity");
  git(["cat-file", "-e", `${value}^{commit}`], cwd);
  return value;
}

function checkoutEvidence(env, cwd, metadata = {}) {
  const testedCommit = knownCommit(git(["rev-parse", "HEAD"], cwd), cwd);
  const headers = git(["cat-file", "-p", testedCommit], cwd).split(
    /\r?\n\r?\n/,
    1,
  )[0];
  const tree = /^tree ([a-f0-9]{40}(?:[a-f0-9]{24})?)$/m.exec(headers)?.[1];
  if (!isSha(tree)) throw new Error("Commit tree unavailable");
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

function proofFromEnvironment(env, cwd) {
  if (env.CI_VERIFIED_STAGING !== "true") return null;
  try {
    const proof = acceptedProof(JSON.parse(env.CI_STAGING_PROOF));
    if (
      !proof ||
      git(["rev-parse", `${knownCommit(proof.commit, cwd)}^{tree}`], cwd) !==
        proof.tree
    )
      return null;
    return proof;
  } catch {
    return null;
  }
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
  let baseRef, headRef, baseSha, headSha, sameRepo, prNumber;
  let repository = env.GITHUB_REPOSITORY ?? event.repository?.full_name;
  if (eventName === "pull_request") {
    const pr = event.pull_request;
    if (
      !pr ||
      typeof pr.base?.ref !== "string" ||
      typeof pr.head?.ref !== "string" ||
      !isRepository(pr.base.repo?.full_name) ||
      !isRepository(pr.head.repo?.full_name)
    )
      throw new Error("Malformed pull request");
    prNumber = event.number ?? pr.number;
    if (
      !isId(prNumber) ||
      (repository && repository !== pr.base.repo.full_name) ||
      (event.repository?.full_name &&
        event.repository.full_name !== pr.base.repo.full_name)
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
    baseSha = knownCommit(pr.base.sha, cwd);
    headSha = knownCommit(pr.head.sha, cwd);
    git(["merge-base", "--is-ancestor", baseSha, checkedOut], cwd);
    git(["merge-base", "--is-ancestor", headSha, checkedOut], cwd);
  } else if (eventName === "push") {
    if (
      typeof event.ref !== "string" ||
      !event.ref.startsWith("refs/heads/") ||
      event.deleted ||
      event.created ||
      event.forced
    )
      throw new Error("Unverified push");
    baseRef = headRef = event.ref.slice("refs/heads/".length);
    baseSha = knownCommit(event.before, cwd);
    headSha = knownCommit(event.after, cwd);
    if (
      checkedOut !== headSha ||
      !isRepository(repository) ||
      (event.repository?.full_name && repository !== event.repository.full_name)
    )
      throw new Error("Push identity mismatch");
  } else {
    throw new Error("Unsupported event");
  }
  return {
    eventName,
    baseRef,
    headRef,
    sameRepo,
    verifiedStaging: env.CI_VERIFIED_STAGING === "true",
    stagingProof: proofFromEnvironment(env, cwd),
    evidence: checkoutEvidence(env, cwd, {
      repository,
      prNumber,
      baseSha,
      headSha,
    }),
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
      "CI promotion evidence unavailable; retaining all regression checks.",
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
    container_required: plan.container_required,
    backend_smoke: plan.backend_smoke,
    reuse_staging: plan.reuse_staging,
    source_run_id: plan.source_run_id ?? "",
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
      `### CI test plan\n\n- Mode: **${plan.mode}**\n- Reason: ${plan.reason}\n- Browser suites: ${plan.files.length}; shards: ${plan.total_shards}\n- Reused full staging run: ${plan.source_run_id ?? "none"}\n- Container validation: ${plan.container_required}\n\n`,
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
