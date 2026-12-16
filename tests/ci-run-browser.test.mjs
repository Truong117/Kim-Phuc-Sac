import assert from "node:assert/strict";
import test from "node:test";
import { browserArguments } from "../tools/ci/run-browser.mjs";
import { browserSpecs } from "../tools/ci/browser-suites.mjs";
import { planCi } from "../tools/ci/plan.mjs";

const full = () => planCi({ eventName: "workflow_dispatch" });
const targeted = () =>
  planCi({
    eventName: "pull_request",
    baseRef: "staging",
    headRef: "feature/spa",
    sameRepo: true,
    files: ["src/pages/Spa/SpaBookings.tsx"],
  });

test("every planned full shard retains every file as input before Playwright partitions it", () => {
  for (const shard of [1, 2, 3, 4]) {
    const args = browserArguments(full(), { shard: String(shard), total: "4" });
    assert.equal(
      args.filter((arg) => arg.endsWith("\\.spec\\.ts$")).length,
      browserSpecs.length,
    );
    assert.ok(args.includes(`--shard=${shard}/4`));
    assert.ok(args.includes("critical-smoke-ui\\.spec\\.ts$"));
    assert.ok(args.includes("--reporter=list,json"));
  }
});

test("targeted selection is literal and cannot expand a filename regex", () => {
  const plan = targeted();
  const args = browserArguments(plan);
  assert.ok(args.includes("spa-ui\\.spec\\.ts$"));
  assert.ok(!args.includes("crm-ui\\.spec\\.ts$"));
  assert.ok(args.includes("critical-smoke-ui\\.spec\\.ts$"));
});

test("a background full run restores all files even when its original gate was targeted", () => {
  const args = browserArguments(targeted(), {
    full: true,
    shard: "3",
    total: "4",
  });
  assert.ok(args.includes("crm-ui\\.spec\\.ts$"));
  assert.ok(args.includes("--shard=3/4"));
});

test("invalid matrix indices, unplanned shards or count mismatches are rejected", () => {
  for (const options of [
    { shard: "0", total: "4" },
    { shard: "5", total: "4" },
    { shard: "1", total: "5" },
    { shard: "x", total: "4" },
    { shard: "1", total: "2" },
    { shard: "1; echo unsafe", total: "4" },
  ])
    assert.throws(() => browserArguments(full(), options));
});

test("empty, missing, unknown, duplicated and incomplete full selections fail instead of passing zero tests", () => {
  for (const patch of [
    { files: [] },
    { files: ["../unexpected.ts"] },
    { mode: "unknown" },
    { files: ["spa-ui.spec.ts", "spa-ui.spec.ts"] },
    { files: ["spa-ui.spec.ts"] },
  ])
    assert.throws(() => browserArguments({ ...targeted(), ...patch }));
  assert.throws(() =>
    browserArguments(
      { ...full(), files: browserSpecs.slice(1) },
      { shard: "1", total: "4" },
    ),
  );
});
