import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { Script } from "node:vm";

const workflow = readFileSync(
  new URL("../.github/workflows/production-health.yml", import.meta.url),
  "utf8",
).replaceAll("\r\n", "\n");
const source = workflow.match(
  /node --input-type=module <<'NODE'\n([\s\S]*?)\n +NODE\n/,
)[1];
const probe = new Script(`(async () => { ${source} })()`);

test("schedule and manual checks are restricted to production main", () => {
  const triggers = workflow.match(/^on:\n([\s\S]*?)\n\S/m)[1];
  assert.equal(
    triggers.replace(/^ *#.*\n/gm, "").trim(),
    `schedule:
    - cron: "*/10 0-14 * * *"
    - cron: "0 15 * * *"
  workflow_dispatch:`,
  );
  assert.match(
    workflow,
    /github\.repository == 'Truong117\/Kim-Phuc-Sac' && github\.ref == 'refs\/heads\/main'/,
  );
  assert.match(workflow, /^permissions: \{\}$/m);
  assert.match(workflow, /^concurrency: production-health$/m);
  assert.doesNotMatch(workflow, /uses:|secrets\./);
});

test("UTC triggers cover every Vietnam slot once, with no extra nightly ticks", () => {
  const minutes = [];
  for (const [, minute, start, end] of workflow.matchAll(
    /- cron: "(\*\/10|0) (\d+)(?:-(\d+))? \* \* \*"/g,
  )) {
    for (let hour = Number(start); hour <= Number(end ?? start); hour++) {
      for (let m = 0; m < 60; m += minute === "0" ? 60 : 10) {
        minutes.push(((hour + 7) % 24) * 60 + m);
      }
    }
  }
  assert.deepEqual(minutes, Array.from({ length: 91 }, (_, i) => 420 + 10 * i));
});

async function runAt(
  instant,
  body = { status: "ok", service: "kps-backend" },
  status = 200,
  event = "schedule",
) {
  let calls = 0;
  const logs = [];
  await probe.runInNewContext({
    process: { env: { GITHUB_RUN_ID: "417", GITHUB_EVENT_NAME: event } },
    console: { log: (line) => logs.push(line) },
    Date: class extends Date {
      constructor() {
        super(instant);
      }
      static now() {
        return new Date(instant).getTime() + 150;
      }
    },
    AbortSignal: {
      timeout(ms) {
        assert.equal(ms, 90_000);
        return AbortSignal.timeout(ms);
      },
    },
    async fetch(url, options) {
      calls++;
      assert.equal(url, "https://kim-phuc-sac.onrender.com/api/health");
      assert.equal(options.method, "GET");
      assert.deepEqual(Object.keys(options.headers), ["User-Agent"]);
      assert.equal(options.headers["User-Agent"], "KPS-Production-Health/417");
      assert.equal(options.redirect, "error");
      assert.ok(options.signal instanceof AbortSignal);
      if (body instanceof Error) throw body;
      return Response.json(body, { status });
    },
  });
  assert.ok(logs[0].includes(`KPS-Production-Health/417 trigger=${event}`));
  assert.equal(
    logs.at(-1),
    calls ? "result=ok status=200 elapsed_ms=150" : "result=skipped reason=outside_hours",
  );
  return calls;
}

test("a full day in Vietnam has 91 ten-minute slots from 07:00 through 22:00", async () => {
  const midnight = Date.parse("2026-12-29T00:00:00+07:00");
  let total = 0;
  for (let minute = 0; minute < 24 * 60; minute += 10) {
    const calls = await runAt(midnight + minute * 60_000);
    assert.equal(calls, minute >= 7 * 60 && minute <= 22 * 60 ? 1 : 0);
    total += calls;
  }
  assert.equal(total, 91);
  assert.equal(await runAt("2026-12-28T23:59:59Z"), 0);
  assert.equal(await runAt("2026-12-29T00:00:00Z"), 1);
  assert.equal(await runAt("2026-12-29T15:00:59Z"), 1);
  assert.equal(await runAt("2026-12-29T15:01:00Z"), 0);
});

test("manual checks respect the same time window as scheduled checks", async () => {
  const manual = (instant) => runAt(instant, undefined, 200, "workflow_dispatch");
  assert.equal(await manual("2026-12-29T06:59:59+07:00"), 0);
  assert.equal(await manual("2026-12-29T13:58:00+07:00"), 1);
  assert.equal(await manual("2026-12-29T22:01:00+07:00"), 0);
});

test("a failed or unrelated health response fails the run", async () => {
  const noon = "2026-12-29T12:00:00+07:00";
  await assert.rejects(runAt(noon, new Error("connection timed out")), /connection timed out/);
  await assert.rejects(runAt(noon, undefined, 503), /Health HTTP 503/);
  await assert.rejects(runAt(noon, { status: "ok" }), /Unexpected KPS/);
  await assert.rejects(
    runAt(noon, { service: "kps-backend", status: "down" }),
    /Unexpected KPS/,
  );
});
