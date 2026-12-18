import assert from "node:assert/strict";
import test from "node:test";
import { browserArguments } from "../tools/ci/run-browser.mjs";
import {
  browserSpecs,
  criticalSmokeSpec,
} from "../tools/ci/browser-suites.mjs";
import { planCi } from "../tools/ci/plan.mjs";

const full = () => planCi({ eventName: "workflow_dispatch" });
const smoke = () => ({
  mode: "main-smoke",
  files: [criticalSmokeSpec],
  total_shards: 1,
  shards: [1],
});

test("all full shards retain every registered file before Playwright partitions tests", () => {
  for (const shard of [1, 2, 3, 4]) {
    const args = browserArguments(full(), { shard: String(shard), total: "4" });
    assert.equal(
      args.filter((arg) => arg.endsWith("\\.spec\\.ts$")).length,
      browserSpecs.length,
    );
    assert.ok(args.includes(`--shard=${shard}/4`));
    assert.ok(args.includes("critical-smoke-ui\\.spec\\.ts$"));
    assert.ok(args.includes("--reporter=list,json"));
    assert.ok(args.includes("--forbid-only"));
  }
});

test("main smoke runs the literal complete critical suite in one shard and prohibits focused tests", () => {
  const args = browserArguments(smoke());
  assert.deepEqual(
    args.filter((arg) => arg.endsWith("\\.spec\\.ts$")),
    ["critical-smoke-ui\\.spec\\.ts$"],
  );
  assert.ok(args.includes("--shard=1/1"));
  assert.ok(args.includes("--forbid-only"));
});

test("invalid matrix indices, incomplete matrices and count mismatches fail closed", () => {
  for (const options of [
    { shard: "0", total: "4" },
    { shard: "5", total: "4" },
    { shard: "1", total: "5" },
    { shard: "x", total: "4" },
    { shard: "1", total: "2" },
    { shard: "1; echo unsafe", total: "4" },
  ])
    assert.throws(() => browserArguments(full(), options));
  for (const shards of [[1], [1, 2, 3], [1, 2, 2, 4], [1, 2, 3, 5]])
    assert.throws(() =>
      browserArguments({ ...full(), shards }, { shard: "1", total: "4" }),
    );
});

test("obsolete shortcuts, empty, unknown and duplicated selections cannot pass zero or partial tests", () => {
  for (const patch of [
    { files: [] },
    { files: ["../unexpected.ts"] },
    { mode: "unknown" },
    { mode: "targeted" },
    { mode: "hotfix" },
    { mode: "postmerge-smoke" },
    { files: ["critical-smoke-ui.spec.ts", "critical-smoke-ui.spec.ts"] },
    { files: ["spa-ui.spec.ts"] },
    { files: [criticalSmokeSpec, "spa-ui.spec.ts"] },
  ])
    assert.throws(() => browserArguments({ ...smoke(), ...patch }));
  assert.throws(() =>
    browserArguments(
      { ...full(), files: browserSpecs.slice(1) },
      { shard: "1", total: "4" },
    ),
  );
  assert.throws(() =>
    browserArguments({ ...full(), shards: [1], total_shards: 1 }),
  );
});
