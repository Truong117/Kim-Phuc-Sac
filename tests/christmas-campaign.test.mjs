import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import ts from "typescript";

const source = await readFile(
  new URL("../src/utils/christmasCampaign.ts", import.meta.url),
  "utf8",
);
const { outputText } = ts.transpileModule(source, {
  compilerOptions: {
    module: ts.ModuleKind.ESNext,
    target: ts.ScriptTarget.ES2022,
  },
});
const campaign = await import(
  "data:text/javascript;base64," + Buffer.from(outputText).toString("base64")
);

function browser(t, locks) {
  const values = new Map();
  const localStorage = {
    getItem(key) {
      return values.get(key) ?? null;
    },
    setItem(key, value) {
      values.set(key, value);
    },
  };
  for (const [name, value] of Object.entries({
    window: { localStorage },
    navigator: { locks },
  })) {
    const original = Object.getOwnPropertyDescriptor(globalThis, name);
    Object.defineProperty(globalThis, name, { configurable: true, value });
    t.after(() => {
      if (original) Object.defineProperty(globalThis, name, original);
      else delete globalThis[name];
    });
  }
  t.mock.method(Date, "now", () => Date.parse("2026-12-24T05:00:00Z"));
  return values;
}

const ready = () => true;

test("campaign covers only 24 and 25 December 2026 in Vietnam", () => {
  for (const [date, expected] of [
    ["2026-12-23T16:59:59.999Z", false],
    ["2026-12-23T17:00:00.000Z", true],
    ["2026-12-24T17:00:00.000Z", true],
    ["2026-12-25T16:59:59.999Z", true],
    ["2026-12-25T17:00:00.000Z", false],
    ["2027-12-24T12:00:00.000Z", false],
  ]) {
    assert.equal(campaign.isChristmasActive(Date.parse(date)), expected, date);
  }
});

test("an existing login can claim exactly once across tabs and remounts", async (t) => {
  let last = Promise.resolve();
  browser(t, {
    request: (_key, cb) => (last = last.then(cb)),
  });
  const tabs = Array.from({ length: 8 }, () => campaign.christmasSession(100));
  assert.equal(await tabs[0].claim(() => false), false);
  const claims = await Promise.all(tabs.map((tab) => tab.claim(ready)));
  assert.equal(claims.filter(Boolean).length, 1);
  const reload = campaign.christmasSession(100);
  assert.equal(reload.status(), "shown");
  assert.equal(await reload.claim(ready), false);
  assert.equal(reload.open(), true);
  reload.markRead();
  assert.equal(tabs[3].status(), "read");
  assert.equal(campaign.christmasSession(100).status(), "read");
});

test("each successful login starts anew and stale tabs cannot consume it", async (t) => {
  browser(t);
  campaign.startChristmasSession(101);
  const old = campaign.christmasSession(101);
  assert.equal(old.open(), true);
  old.markRead();
  campaign.endChristmasSession(101);
  assert.equal(old.open(), false);
  campaign.startChristmasSession(101);
  old.markRead();
  assert.equal(await old.claim(ready), false);
  const fresh = campaign.christmasSession(101);
  assert.equal(fresh.status(), "new");
  assert.equal(await fresh.claim(ready), true);
  assert.equal(campaign.christmasSession(102).status(), "new");
  campaign.startChristmasSession(101);
  assert.equal(fresh.status(), "expired");
  assert.equal(campaign.christmasSession(101).status(), "new");
});

test("blocked storage and rejected locks do not interrupt login or manual viewing", async (t) => {
  browser(t, {
    request: async () => {
      throw new Error("denied");
    },
  });
  Object.defineProperty(window, "localStorage", {
    get() {
      throw new Error("unavailable");
    },
  });
  campaign.startChristmasSession(103);
  const tab = campaign.christmasSession(103);
  assert.equal(await tab.claim(ready), true);
  assert.equal(await campaign.christmasSession(103).claim(ready), false);
  tab.markRead();
  assert.equal(campaign.christmasSession(103).status(), "read");
  campaign.endChristmasSession(103);
  assert.equal(tab.status(), "expired");
});

test("time window is checked again when queued actions actually run", async (t) => {
  const values = browser(t);
  const tab = campaign.christmasSession(104);
  Date.now.mock.mockImplementation(() => campaign.christmasEnd);
  campaign.startChristmasSession(104);
  assert.equal(await tab.claim(ready), false);
  assert.equal(tab.open(), false);
  tab.markRead();
  assert.equal(values.size, 0);
});
