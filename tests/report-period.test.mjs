import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import ts from "typescript";
const moduleUrl = (code) =>
  `data:text/javascript;base64,${Buffer.from(ts.transpileModule(code, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 } }).outputText).toString("base64")}`;
const dates = moduleUrl(
  await readFile(new URL("../src/utils/dateOnly.ts", import.meta.url), "utf8"),
);
const period = await import(
  moduleUrl(
    (
      await readFile(
        new URL("../src/utils/reportPeriod.ts", import.meta.url),
        "utf8",
      )
    ).replace('"./dateOnly"', JSON.stringify(dates)),
  )
);
test("calendar months keep their actual lengths and December crosses the year", () => {
  for (const [today, start, end, days] of [
    ["2024-03-01", "2024-02-01", "2024-02-29", 29],
    ["2025-03-01", "2025-02-01", "2025-02-28", 28],
    ["2026-12-01", "2026-11-01", "2026-11-30", 30],
    ["2027-01-01", "2026-12-01", "2026-12-31", 31],
  ]) {
    const range = period.defaultReportRange("month", today);
    assert.deepEqual(range, { start, end });
    assert.equal(period.reportRangeDays(range), days);
    assert.equal(period.isFullReportMonth(range), true);
  }
});
test("custom ranges and report weeks use date-only arithmetic", () => {
  assert.equal(
    period.reportRangeDays({ start: "2026-10-20", end: "2026-11-10" }),
    22,
  );
  assert.equal(
    period.reportRangeDays({ start: "2026-11-30", end: "2026-11-30" }),
    1,
  );
  assert.equal(
    period.reportRangeDays({ start: "2026-02-30", end: "2026-03-01" }),
    0,
  );
  assert.deepEqual(period.reportWeek("2026-11-24"), {
    start: "2026-11-22",
    end: "2026-11-28",
  });
});
