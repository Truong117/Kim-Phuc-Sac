import { expect, test, type Page } from "@playwright/test";
import type { ReportedSalesTotals } from "../src/types/reportedSales";

function totals(
  revenue: string | null,
  quantity: string | null,
): ReportedSalesTotals {
  const metric = (value: string | null, unit: string) => ({
    status: value === null ? ("not_reported" as const) : ("confirmed" as const),
    value,
    unit,
    source_report_count: value === null ? 0 : 2,
    breakdown: value === null ? [] : [{ unit, value }],
    issues: [],
  });
  return {
    version: "reported-sales-v1",
    report_count: 2,
    revenue: metric(revenue, "VND"),
    quantity: metric(quantity, "sản phẩm"),
  };
}
async function setup(
  page: Page,
  manager: boolean,
  override?: ReportedSalesTotals,
) {
  await page.clock.setFixedTime(new Date("2026-12-02T04:00:00Z"));
  const requests: { path: string; method: string }[] = [];
  await page.route("**/api/**", async (route) => {
    const request = route.request(),
      url = new URL(request.url());
    requests.push({ path: url.pathname, method: request.method() });
    let json: unknown;
    if (url.pathname === "/api/auth/me")
      json = {
        id: 1,
        name: "Nhân viên A",
        email: "a@example.test",
        role: { name: manager ? "Admin" : "Office Staff" },
        organization: { id: 1, name: "KPS Test" },
        department: null,
        location: null,
      };
    else if (url.pathname === "/api/navigation")
      json = {
        items: manager
          ? ["ai.insights", "reports.history"]
          : ["reports.history"],
      };
    else if (url.pathname === "/api/workspaces")
      json = { workspaces: [{ id: "internal", home: "/", sections: [] }] };
    else if (url.pathname.endsWith("/periods")) json = { data: [] };
    else if (url.pathname.endsWith("/preview")) {
      const days = Number(url.searchParams.get("days"));
      const sales =
        override ??
        totals(
          days === 1 ? "1500000" : days === 7 ? "2000000" : "3000000",
          days === 1 ? "10" : days === 7 ? "30" : "35",
        );
      json = {
        data: {
          enabled: false,
          mode: "fake",
          period: {
            start_date: url.searchParams.get("start_date"),
            end_date: url.searchParams.get("end_date"),
            days,
            timezone: "Asia/Ho_Chi_Minh",
          },
          departments: [],
          max_days_back: 365,
          work_counts: {
            reports: 2,
            items: 2,
            completed: 2,
            in_progress: 0,
            blocked: 0,
          },
          employees: [
            {
              employee_id: 1,
              name: "Nhân viên A",
              department_name: null,
              sales_metrics: totals("1500000", "10"),
            },
          ],
          source_reports: [],
          run: null,
          latest_attempt: null,
          sales_metrics: sales,
        },
      };
    } else if (url.pathname === "/api/reports/my-summary") {
      const start = url.searchParams.get("start_date")!,
        end = url.searchParams.get("end_date")!;
      const days =
        Math.round((Date.parse(end) - Date.parse(start)) / 86400000) + 1;
      json = {
        data: {
          period: {
            start_date: start,
            end_date: end,
            days,
            timezone: "Asia/Ho_Chi_Minh",
          },
          status: "not_analyzed",
          employee: null,
          source_reports: [],
          source_changed: false,
          updating: false,
          captured_at: null,
          is_mock: false,
          sales_metrics:
            override ??
            totals(
              days === 1 ? "500000" : days === 7 ? "1000000" : "2500000",
              days === 1 ? "2" : days === 7 ? "5" : "15",
            ),
        },
      };
    } else
      json = {
        data: [],
        unread_count: 0,
        meta: { total: 0, current_page: 1, last_page: 1 },
      };
    await route.fulfill({ json });
  });
  await page.goto(
    manager
      ? "/ai/insights?view=daily&end=2026-11-01&days=1"
      : "/reports/my-summary?view=month&start=2026-11-01&end_date=2026-11-30&days=30",
  );
  await expect(
    page.getByRole("heading", {
      name: manager ? "Phân tích AI" : "Tổng hợp báo cáo của tôi",
      exact: true,
    }),
  ).toBeVisible();
  return requests;
}
const figures = (page: Page, manager = true) =>
  page.getByRole("region", {
    name: manager
      ? "Số liệu bán hàng trong phạm vi đang xem"
      : "Số liệu bán hàng của tôi",
    exact: true,
  });

test("manager sees sales totals for all three periods without creating AI", async ({
  page,
}, testInfo) => {
  await page.setViewportSize({ width: 1440, height: 1100 });
  const requests = await setup(page, true);
  for (const [mode, money, quantity] of [
    ["Ngày", "1.500.000 đồng", "10 sản phẩm"],
    ["Tuần", "2.000.000 đồng", "30 sản phẩm"],
    ["Tháng", "3.000.000 đồng", "35 sản phẩm"],
  ]) {
    await page
      .getByRole("navigation", { name: "Kỳ báo cáo" })
      .getByRole("button", { name: mode, exact: true })
      .click();
    await expect(figures(page).getByText(money, { exact: true })).toBeVisible();
    await expect(
      figures(page).getByText(quantity, { exact: true }),
    ).toBeVisible();
  }
  await page.screenshot({
    path: testInfo.outputPath("company-sales-totals.png"),
    fullPage: true,
    animations: "disabled",
  });
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});

test("personal mobile totals work before AI and expose no company generation", async ({
  page,
}, testInfo) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const requests = await setup(page, false);
  await expect(
    figures(page, false).getByText("2.500.000 đồng", { exact: true }),
  ).toBeVisible();
  await expect(
    figures(page, false).getByText("15 sản phẩm", { exact: true }),
  ).toBeVisible();
  for (const [mode, money] of [
    ["Ngày", "500.000 đồng"],
    ["Tuần", "1.000.000 đồng"],
    ["Tháng", "2.500.000 đồng"],
  ]) {
    await page
      .getByRole("navigation", { name: "Kỳ báo cáo" })
      .getByRole("button", { name: mode, exact: true })
      .click();
    await expect(
      figures(page, false).getByText(money, { exact: true }),
    ).toBeVisible();
  }
  await expect(
    page.getByRole("link", { name: "Phân tích AI", exact: true }),
  ).toHaveCount(0);
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth,
    ),
  ).toBe(true);
  await page.screenshot({
    path: testInfo.outputPath("personal-sales-totals-mobile.png"),
    fullPage: true,
    animations: "disabled",
  });
  expect(requests.every((r) => r.method === "GET")).toBe(true);
  expect(requests.some((r) => r.path.startsWith("/api/ai/"))).toBe(false);
});

test("unconfirmed figures show source review and keep incompatible units separate", async ({
  page,
}) => {
  const sales = totals(null, null);
  const issue = {
    report_id: 101,
    item_id: 1010,
    date: "2026-11-01",
    quote: "Doanh thu từ đơn DH001: 500.000 đồng",
    reason: "duplicate_order" as const,
  };
  sales.revenue = {
    ...sales.revenue,
    status: "needs_confirmation",
    source_report_count: 2,
    issues: [issue],
  };
  sales.quantity = {
    ...sales.quantity,
    status: "needs_confirmation",
    source_report_count: 2,
    breakdown: [
      { unit: "chai", value: "10" },
      { unit: "thùng", value: "2" },
    ],
    issues: [{ ...issue, reason: "mixed_units" }],
  };
  const requests = await setup(page, true, sales);
  const region = figures(page);
  await expect(
    region.getByText("Chưa đủ căn cứ để chốt tổng", { exact: true }),
  ).toHaveCount(2);
  await expect(region.getByText("10 chai", { exact: true })).toBeVisible();
  await expect(region.getByText("2 thùng", { exact: true })).toBeVisible();
  await expect(region.getByText("12 sản phẩm", { exact: true })).toHaveCount(0);
  await region.locator("dl > div").first().locator("summary").click();
  await expect(
    region.getByRole("link", { name: /Báo cáo #101/ }),
  ).toHaveAttribute("href", "/reports/101#work-item-1010");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});

for (const missing of [true, false])
  test(`${missing ? "missing" : "explicit zero"} sales figures stay distinct`, async ({
    page,
  }) => {
    await setup(page, true, totals(missing ? null : "0", missing ? null : "0"));
    const region = figures(page);
    if (missing) {
      await expect(
        region.getByText("Chưa có số liệu", { exact: true }),
      ).toHaveCount(2);
      await expect(region.getByText("0 đồng", { exact: true })).toHaveCount(0);
    } else {
      await expect(region.getByText("0 đồng", { exact: true })).toBeVisible();
      await expect(
        region.getByText("0 sản phẩm", { exact: true }),
      ).toBeVisible();
    }
  });

test("declared revenue stays visible when product names lack quantities", async ({
  page,
}) => {
  const sales = totals("7000000", null);
  sales.quantity = {
    ...sales.quantity,
    status: "needs_confirmation",
    source_report_count: 2,
    issues: [
      {
        report_id: 101,
        item_id: 1010,
        date: "2026-11-02",
        reason: "product_quantity",
        quote: "kem đêm, kem ngày, mặt nạ, B5",
      },
    ],
  };
  const requests = await setup(page, true, sales);
  const region = figures(page);
  await expect(
    region.getByText("7.000.000 đồng", { exact: true }),
  ).toBeVisible();
  await expect(
    region.getByText("Chưa đủ căn cứ để chốt tổng", { exact: true }),
  ).toHaveCount(1);
  await region.locator("dl > div").nth(1).locator("summary").click();
  await expect(
    region.getByText(
      "Có tên sản phẩm nhưng chưa ghi đủ số lượng; không mặc định mỗi tên là một sản phẩm.",
      { exact: true },
    ),
  ).toBeVisible();
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});
