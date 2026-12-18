import { appendFileSync, existsSync, readFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { browserSpecs, criticalSmokeSpec } from "./browser-suites.mjs";

export function browserArguments(plan, { shard = "1", total = "1" } = {}) {
  const index = Number(shard),
    count = Number(total);
  if (
    !Number.isSafeInteger(index) ||
    !Number.isSafeInteger(count) ||
    count < 1 ||
    count > 4 ||
    index < 1 ||
    index > count
  )
    throw new Error("Invalid browser shard");
  if (!plan || !["full", "main-smoke"].includes(plan.mode))
    throw new Error("Invalid test plan");
  const files = plan.files;
  if (
    !Array.isArray(files) ||
    files.length < count ||
    new Set(files).size !== files.length ||
    files.some((file) => !browserSpecs.includes(file))
  )
    throw new Error("Invalid or empty browser selection");
  if (
    count !== plan.total_shards ||
    !Array.isArray(plan.shards) ||
    plan.shards.length !== count ||
    plan.shards.some((value, position) => value !== position + 1)
  )
    throw new Error("Shard differs from approved test plan");
  if (
    plan.mode === "full" &&
    (count !== 4 ||
      files.length !== browserSpecs.length ||
      browserSpecs.some((file) => !files.includes(file)))
  )
    throw new Error("Full plan must include every browser file in four shards");
  if (
    plan.mode === "main-smoke" &&
    (count !== 1 || files.length !== 1 || files[0] !== criticalSmokeSpec)
  )
    throw new Error("Main smoke must use the complete critical smoke suite");
  if (!files.includes(criticalSmokeSpec))
    throw new Error("Critical smoke coverage cannot be removed");
  const selected = files.map(
    (file) => file.replace(/[.*+?^${}()|[\]\\]/g, "\\$&") + "$",
  );
  return [
    "node_modules/@playwright/test/cli.js",
    "test",
    "--config",
    "playwright.report-validation.config.ts",
    ...selected,
    `--shard=${index}/${count}`,
    "--forbid-only",
    "--reporter=list,json",
  ];
}

function main() {
  if (process.argv.length > 2) throw new Error("Unsupported browser option");
  const plan = JSON.parse(readFileSync(".ci/plan.json", "utf8"));
  const shard = process.env.CI_BROWSER_SHARD ?? "1";
  const args = browserArguments(plan, {
    shard,
    total: process.env.CI_BROWSER_TOTAL_SHARDS ?? "1",
  });
  for (const file of plan.files) {
    if (!existsSync(resolve("e2e", file)))
      throw new Error("Selected browser test is missing");
  }
  if (
    process.env.CI_BROWSER_PREBUILT === "true" &&
    !existsSync("dist/index.html")
  )
    throw new Error("Tested frontend build is missing");
  const report = resolve(`.ci/browser-results-${shard}.json`);
  const start = Date.now();
  const result = spawnSync(process.execPath, args, {
    stdio: "inherit",
    env: { ...process.env, PLAYWRIGHT_JSON_OUTPUT_FILE: report },
  });
  const duration = Math.round((Date.now() - start) / 1000);
  let counts = "";
  try {
    const { stats } = JSON.parse(readFileSync(report, "utf8"));
    counts = `; ${stats.expected ?? 0} passed, ${stats.unexpected ?? 0} failed, ${stats.skipped ?? 0} skipped`;
  } catch {
    /* Nonzero exit is preserved even when Playwright could not write diagnostics. */
  }
  const text = `Browser ${plan.mode} shard ${shard}/${process.env.CI_BROWSER_TOTAL_SHARDS ?? "1"}: ${duration}s${counts}.`;
  console.log(text);
  if (process.env.GITHUB_STEP_SUMMARY)
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, `\n${text}\n`);
  process.exitCode = result.status ?? 1;
}

if (
  process.argv[1] &&
  import.meta.url === pathToFileURL(resolve(process.argv[1])).href
)
  main();
