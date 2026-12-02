import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import ts from "typescript";
const source = await readFile(
  new URL("../src/utils/reportSales.ts", import.meta.url),
  "utf8",
);
const code = ts.transpileModule(source, {
  compilerOptions: {
    module: ts.ModuleKind.ESNext,
    target: ts.ScriptTarget.ES2022,
  },
}).outputText;
const sales = await import(
  `data:text/javascript;base64,${Buffer.from(code).toString("base64")}`
);
test("sales values preserve all digits and fixed decimal places without float conversion", () => {
  assert.equal(
    sales.formatReportedSalesValue("9000000000000001"),
    "9.000.000.000.000.001",
  );
  assert.equal(sales.formatReportedSalesValue("1500000"), "1.500.000");
  assert.equal(sales.formatReportedSalesValue("0.3"), "0,3");
  assert.equal(sales.formatReportedSalesValue("0"), "0");
  for (const value of [null, "NaN", "-5", "1e6", "1,5"])
    assert.equal(sales.formatReportedSalesValue(value), null);
});
test("saved AI sales totals can be hidden without removing production figures", () => {
  for (const label of [
    "Doanh thu",
    "Sản phẩm đã bán",
    "Tổng số lượng sản phẩm đã bán",
    "Bán hàng",
    "Số sản phẩm đã bán",
    "Bán sản phẩm",
  ])
    assert.equal(sales.isReportedSalesMetric(label), true, label);
  for (const label of [
    "Video đã dựng",
    "Ảnh đã đăng trên trang Bán Hàng",
    "Sản phẩm đã hoàn thiện",
  ])
    assert.equal(sales.isReportedSalesMetric(label), false, label);
});
