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

test("only the production repository schedules checks, including a single check at 22:00", () => {
  const triggers = workflow.match(/^on:\n([\s\S]*?)\n\S/m)[1];
  assert.equal(
    triggers.trim(),
    `schedule:
    - cron: "*/10 7-21 * * *"
      timezone: "Asia/Ho_Chi_Minh"
    - cron: "0 22 * * *"
      timezone: "Asia/Ho_Chi_Minh"`,
  );
  assert.match(
    workflow,
    /github\.repository == 'Truong117\/Kim-Phuc-Sac' && github\.ref == 'refs\/heads\/main'/,
  );
  assert.match(workflow, /^permissions: \{\}$/m);
  assert.match(workflow, /^concurrency: production-health$/m);
  assert.doesNotMatch(workflow, /uses:|secrets\./);
});

async function runAt(
  instant,
  body = { status: "ok", service: "kps-backend" },
  status = 200,
) {
  let calls = 0;
  await probe.runInNewContext({
    Date: class extends Date {
      constructor() {
        super(instant);
      }
    },
    AbortSignal,
    async fetch(url, options) {
      calls++;
      assert.equal(url, "https://kim-phuc-sac.onrender.com/api/health");
      assert.equal(options.method, "GET");
      assert.equal(options.redirect, "error");
      assert.ok(options.signal instanceof AbortSignal);
      return Response.json(body, { status });
    },
  });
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

test("a failed or unrelated health response fails the run", async () => {
  const noon = "2026-12-29T12:00:00+07:00";
  await assert.rejects(runAt(noon, undefined, 503), /Health HTTP 503/);
  await assert.rejects(runAt(noon, { status: "ok" }), /Unexpected KPS/);
  await assert.rejects(
    runAt(noon, { service: "kps-backend", status: "down" }),
    /Unexpected KPS/,
  );
});
