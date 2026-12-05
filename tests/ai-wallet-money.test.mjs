import assert from "node:assert/strict";
import { test } from "node:test";
import { moduleFrom } from "./helpers/load-spa-module.mjs";
const { aiWalletMicros: micros, aiWalletMoney: money } = await moduleFrom(
  "src/utils/aiWallet.ts",
);
test("wallet parses decimal comma and microUSD without rounding the underlying amount", () => {
  for (const [text, value] of [
    ["1,20", 1200000],
    ["1.000001", 1000001],
    ["0.000001", 1],
    ["-0,50", -500000],
    ["9999999.999999", 9999999999999],
  ])
    assert.equal(micros(text), value);
});
test("wallet rejects ambiguous grouping, exponent and excess decimal precision", () => {
  for (const text of [
    "",
    "1.000,00",
    "1,000,001",
    "1e3",
    "+10",
    "10.0000001",
    "Infinity",
    "NaN",
    "10 USD",
  ])
    assert.equal(micros(text), null);
});
test("wallet rounds presentation to two decimals and preserves a small reconciliation adjustment", () => {
  assert.equal(money(1234567), "1,23 USD");
  assert.equal(money(1235000), "1,24 USD");
  assert.equal(money(-250000), "-0,25 USD");
  assert.equal(micros("1,20") + micros("10"), 11200000);
});
