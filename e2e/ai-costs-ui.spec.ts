import { expect, test, type Page } from "@playwright/test";
import type { AiCostData, AiCostMetrics } from "../src/types/aiCosts";

function response(url: URL, empty: boolean): AiCostData {
  const filtered = url.searchParams.get("feature") === "daily_report_document";
  const summary: AiCostMetrics = {
    records: empty ? 0 : filtered ? 1 : 23,
    attempts: empty ? 0 : filtered ? 1 : 26,
    input_tokens: empty ? 0 : 10000,
    output_tokens: empty ? 0 : 2500,
    estimated_cost_microusd: empty ? 0 : filtered ? 12000 : 323456,
    reserved_cost_microusd: empty ? 0 : 500000,
    completed: empty ? 0 : 20,
    failed: empty ? 0 : 1,
    rejected: empty ? 0 : 1,
    running: empty ? 0 : 1,
    missing_usage: empty ? 0 : 1,
    retried_records: empty ? 0 : 2,
  };
  const page = Number(url.searchParams.get("page") ?? "1");
  return {
    period: {
      start_date: url.searchParams.get("start_date")!,
      end_date: url.searchParams.get("end_date")!,
      timezone: "Asia/Ho_Chi_Minh",
    },
    environment: "production",
    currency: "USD",
    fetched_at: "2026-12-02T18:30:00Z",
    summary,
    daily: [{ key: "2026-12-01", ...summary }],
    features: [
      {
        key: filtered ? "daily_report_document" : "work_report_analysis",
        ...summary,
      },
    ],
    models: [{ key: "gpt-6.1-sol", ...summary }],
    options: {
      features: ["work_report_analysis", "daily_report_document"],
      models: ["gpt-6.1-sol", "gpt-6-luna"],
    },
    records: empty
      ? []
      : Array.from(
          { length: filtered ? 1 : page === 1 ? 20 : 3 },
          (_, index) => ({
            id: 100 - (page - 1) * 20 - index,
            feature: filtered
              ? "daily_report_document"
              : "work_report_analysis",
            model: "gpt-6.1-sol",
            status: index === 0 ? "failed" : "completed",
            attempts: index === 0 ? 3 : 1,
            reservation_version: 1,
            input_tokens: index === 0 ? null : 100,
            output_tokens: index === 0 ? null : 20,
            estimated_cost_microusd: 1234,
            reserved_cost_microusd: 0,
            started_at: "2026-12-01T03:00:00Z",
            error_code: index === 0 ? "AI_TIMEOUT" : null,
          }),
        ),
    pagination: {
      page,
      last_page: filtered || empty ? 1 : 2,
      total: summary.records,
      per_page: 20,
    },
  };
}

async function setup(page: Page, allowed = true) {
  await page.clock.install({ time: new Date("2026-12-02T18:30:00Z") });
  const calls: { url: URL; method: string }[] = [];
  const state = { status: 200, empty: false };
  await page.route("**/api/**", async (route) => {
    const url = new URL(route.request().url());
    let json: unknown = {};
    let status = 200;
    if (url.pathname === "/api/auth/me")
      json = {
        id: 1,
        name: "KPS Test",
        email: "test@example.test",
        role: { name: "Test role" },
        organization: { id: 1, name: "KPS" },
        department: null,
        location: null,
      };
    else if (url.pathname === "/api/navigation")
      json = {
        items: allowed ? ["ai.insights", "ai.costs"] : ["reports.history"],
      };
    else if (url.pathname === "/api/workspaces")
      json = { workspaces: [{ id: "internal", home: "/", sections: [] }] };
    else if (url.pathname === "/api/ai/costs") {
      calls.push({ url, method: route.request().method() });
      status = state.status;
      json =
        status === 200
          ? { data: response(url, state.empty) }
          : { message: "Failed" };
    } else if (url.pathname.includes("notifications"))
      json = { data: [], unread_count: 0, meta: { unread_count: 0 } };
    else if (url.pathname.includes("periods")) json = { data: [] };
    else if (url.pathname.includes("/ai/"))
      throw new Error(`Unexpected AI request: ${url.pathname}`);
    await route.fulfill({
      status,
      contentType: "application/json",
      body: JSON.stringify(json),
    });
  });
  await page.goto("/ai/costs");
  return { calls, state };
}

test("cost dashboard reads metadata with VN default dates, refresh and filters only GET", async ({
  page,
}, testInfo) => {
  const { calls } = await setup(page);
  await expect(page.getByTestId("cost-estimated")).toContainText("0,323456");
  expect(calls.at(-1)!.url.searchParams.get("start_date")).toBe("2026-12-01");
  expect(calls.at(-1)!.url.searchParams.get("end_date")).toBe("2026-12-03");
  await expect(page.getByText(/không phải số dư hay hóa đơn/)).toBeVisible();
  await expect(page.getByText(/1 bản ghi thiếu usage/)).toBeVisible();
  await expect(page.getByText("AI_TIMEOUT", { exact: true })).toBeVisible();
  await expect(page.getByText("Chưa rõ", { exact: true })).toHaveCount(2);
  await page.screenshot({
    path: testInfo.outputPath("ai-costs-desktop.png"),
    fullPage: true,
    animations: "disabled",
  });
  const panel = await page
    .getByRole("button", { name: "Áp dụng", exact: true })
    .boundingBox();
  expect(panel!.x).toBeGreaterThan(290);
  const count = calls.length;
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(page.getByTestId("cost-estimated")).toBeVisible();
  expect(calls.length).toBe(count + 1);
  await page.clock.fastForward(120000);
  expect(calls.length).toBe(count + 1);
  await page.getByLabel("Từ ngày", { exact: true }).fill("2025-01-01");
  await page.getByLabel("Đến ngày", { exact: true }).fill("2025-01-31");
  await page
    .getByLabel("Chức năng", { exact: true })
    .selectOption("daily_report_document");
  await page.getByLabel("Model", { exact: true }).selectOption("gpt-6-luna");
  await page.getByRole("button", { name: "Áp dụng", exact: true }).click();
  await expect(page.getByTestId("cost-estimated")).toContainText("0,0120");
  const last = calls.at(-1)!.url.searchParams;
  expect(Object.fromEntries(last)).toMatchObject({
    start_date: "2025-01-01",
    end_date: "2025-01-31",
    feature: "daily_report_document",
    model: "gpt-6-luna",
    page: "1",
  });
  expect(calls.every((call) => call.method === "GET")).toBe(true);
});

test("cost list pages without changing totals and excessive date ranges do not request data", async ({
  page,
}) => {
  const { calls } = await setup(page);
  await expect(page.getByText("Trang 1 / 2", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Trang sau", exact: true }).click();
  await expect(page.getByText("Trang 2 / 2", { exact: true })).toBeVisible();
  await expect(page.getByTestId("cost-estimated")).toContainText("0,323456");
  expect(calls.at(-1)!.url.searchParams.get("page")).toBe("2");
  await expect(
    page.getByRole("button", { name: "Trang sau", exact: true }),
  ).toBeDisabled();
  const panel = await page
    .getByRole("button", { name: "Áp dụng", exact: true })
    .boundingBox();
  expect(panel!.x).toBeGreaterThan(290);
  const count = calls.length;
  await page.getByLabel("Từ ngày", { exact: true }).fill("2026-08-01");
  await page.getByRole("button", { name: "Áp dụng", exact: true }).click();
  await expect(page.getByRole("alert")).toContainText("tối đa 93 ngày");
  expect(calls.length).toBe(count);
});

test("empty, failure, retry and API permission denial do not display stale costs", async ({
  page,
}) => {
  const { state } = await setup(page);
  await expect(page.getByTestId("cost-estimated")).toBeVisible();
  state.status = 503;
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(page.getByRole("alert")).toContainText("Không tải được dữ liệu");
  await expect(page.getByTestId("cost-estimated")).toHaveCount(0);
  state.status = 200;
  state.empty = true;
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(
    page.getByText("Chưa có dữ liệu AI trong khoảng thời gian và bộ lọc này.", {
      exact: true,
    }),
  ).toBeVisible();
  await expect(page.getByRole("table")).toHaveCount(0);
  state.status = 403;
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(page.getByRole("alert")).toContainText(
    "không có quyền xem chi phí AI",
  );
});

test("staff cannot navigate to costs or request cost data", async ({
  page,
}) => {
  const { calls } = await setup(page, false);
  await expect(
    page.getByRole("heading", { name: "Không có quyền truy cập", exact: true }),
  ).toBeVisible();
  expect(calls).toHaveLength(0);
  await expect(
    page.getByRole("link", { name: "Chi phí AI", exact: true }),
  ).toHaveCount(0);
});

test("cost page fits mobile and remains readable in dark mode", async ({
  page,
}, testInfo) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await setup(page);
  await expect(page.getByTestId("cost-estimated")).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth,
    ),
  ).toBe(true);
  await page.screenshot({
    path: testInfo.outputPath("ai-costs-mobile.png"),
    fullPage: true,
    animations: "disabled",
  });
  await page.evaluate(() => document.documentElement.classList.add("dark"));
  await page.screenshot({
    path: testInfo.outputPath("ai-costs-dark.png"),
    fullPage: true,
    animations: "disabled",
  });
  await expect(
    page.getByRole("button", { name: "Áp dụng", exact: true }),
  ).toBeVisible();
});
