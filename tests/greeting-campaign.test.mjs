import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import ts from "typescript";

const source = await readFile(
  new URL("../src/utils/greetingCampaign.ts", import.meta.url),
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
const christmasSession = (id) => campaign.greetingSession(id, campaign.christmas);

test("campaign covers only 24 and 25 December 2026 in Vietnam", () => {
  for (const [date, expected] of [
    ["2026-12-23T16:59:59.999Z", false],
    ["2026-12-23T17:00:00.000Z", true],
    ["2026-12-24T17:00:00.000Z", true],
    ["2026-12-25T16:59:59.999Z", true],
    ["2026-12-25T17:00:00.000Z", false],
    ["2027-12-24T12:00:00.000Z", false],
  ]) {
    assert.equal(campaign.activeCampaign(Date.parse(date)) === campaign.christmas, expected, date);
  }
});

test("an existing login can claim exactly once across tabs and remounts", async (t) => {
  let last = Promise.resolve();
  browser(t, {
    request: (_key, cb) => (last = last.then(cb)),
  });
  const tabs = Array.from({ length: 8 }, () => christmasSession(100));
  assert.equal(await tabs[0].claim(() => false), false);
  const claims = await Promise.all(tabs.map((tab) => tab.claim(ready)));
  assert.equal(claims.filter(Boolean).length, 1);
  const reload = christmasSession(100);
  assert.equal(reload.status(), "shown");
  assert.equal(await reload.claim(ready), false);
  assert.equal(reload.open(), true);
  reload.markRead();
  assert.equal(tabs[3].status(), "read");
  assert.equal(christmasSession(100).status(), "read");
});

test("each successful login starts anew and stale tabs cannot consume it", async (t) => {
  browser(t);
  campaign.startGreetingSession(101);
  const old = christmasSession(101);
  assert.equal(old.open(), true);
  old.markRead();
  campaign.endGreetingSession(101);
  assert.equal(old.open(), false);
  campaign.startGreetingSession(101);
  old.markRead();
  assert.equal(await old.claim(ready), false);
  const fresh = christmasSession(101);
  assert.equal(fresh.status(), "new");
  assert.equal(await fresh.claim(ready), true);
  assert.equal(christmasSession(102).status(), "new");
  campaign.startGreetingSession(101);
  assert.equal(fresh.status(), "expired");
  assert.equal(christmasSession(101).status(), "new");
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
  campaign.startGreetingSession(103);
  const tab = christmasSession(103);
  assert.equal(await tab.claim(ready), true);
  assert.equal(await christmasSession(103).claim(ready), false);
  tab.markRead();
  assert.equal(christmasSession(103).status(), "read");
  campaign.endGreetingSession(103);
  assert.equal(tab.status(), "expired");
});

test("time window is checked again when queued actions actually run", async (t) => {
  const values = browser(t);
  const tab = christmasSession(104);
  Date.now.mock.mockImplementation(() => campaign.christmas.end);
  campaign.startGreetingSession(104);
  assert.equal(await tab.claim(ready), false);
  assert.equal(tab.open(), false);
  tab.markRead();
  assert.equal(values.size, 0);
});

test("New Year follows the Vietnam schedule, through the whole of Jan 5", () => {
  const { newYear, activeCampaign, nextBoundary } = campaign;
  const start = Date.parse("2026-12-31T00:00:00Z");
  const end = Date.parse("2027-01-05T17:00:00Z");
  assert.equal(activeCampaign(start - 1), undefined);
  assert.equal(nextBoundary(start - 1), start);
  assert.equal(activeCampaign(start), newYear);
  assert.equal(nextBoundary(start), end);
  assert.equal(activeCampaign(end - 1), newYear);
  assert.equal(activeCampaign(end), undefined);
  assert.equal(nextBoundary(end), undefined);
});

test("one card per login and all seven before the next shuffle, independently per user", async (t) => {
  const values = browser(t, { request: async (_, callback) => callback() });
  const { startGreetingSession, endGreetingSession, newYear, greetingSession } = campaign;
  Date.now.mock.mockImplementation(() => newYear.start - 1);
  startGreetingSession(201);
  assert.equal(values.size, 0);
  Date.now.mock.mockImplementation(() => newYear.start);
  const tabs = [201, 201, 202].map(id => greetingSession(id, newYear));
  assert.deepEqual(await Promise.all(tabs.map(tab => tab.claim(ready))), [true, false, true]);
  assert.equal(tabs[0].index(), tabs[1].index());
  let previous = -1;
  for (let batch = 0; batch < 4; batch++) {
    const seen = new Set();
    for (let n = 0; n < 7; n++) {
      const current = greetingSession(201, newYear);
      const index = current.index();
      assert.notEqual(previous, index);
      assert.equal(current.open(), true);
      current.markRead();
      const refresh = greetingSession(201, newYear);
      assert.equal(await refresh.claim(ready), false);
      assert.equal(refresh.status(), "read");
      assert.equal(refresh.index(), index);
      endGreetingSession(201);
      assert.equal(current.status(), "expired");
      startGreetingSession(201);
      assert.equal(current.open(), false);
      seen.add(index);
      previous = index;
    }
    assert.deepEqual(seen, new Set([0, 1, 2, 3, 4, 5, 6]));
  }
  assert.equal(tabs[2].status(), "shown");
  Date.now.mock.mockImplementation(() => newYear.end);
  assert.equal(tabs[2].open(), false);
  assert.equal(await greetingSession(201, newYear).claim(ready), false);
});
