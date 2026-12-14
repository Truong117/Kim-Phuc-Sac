import { expect, test, type Page } from "@playwright/test";
import type {
  DailyReport,
  SaveReportInput,
  TodayReportState,
} from "../src/types/reports";

const businessDate = "2026-12-14";
const employee = {
  id: 10001,
  name: "Nhân viên smoke",
  email: "smoke@example.test",
  role: { name: "Office Staff" },
  organization: { id: 1, name: "KPS Test" },
  department: null,
  location: null,
};

async function mockApi(
  page: Page,
  options: { anonymous?: boolean; rejectFirstSave?: boolean } = {},
) {
  const requests: { path: string; method: string }[] = [];
  const submissions: SaveReportInput[] = [];
  const today: TodayReportState = {
    business_date: businessDate,
    cutoff_at: "2099-12-14T23:00:00+07:00",
    is_working_day: true,
    is_window_closed: false,
    reporting_required: true,
    report: null,
    actions: { can_create: true },
  };
  await page.clock.setFixedTime(new Date(businessDate + "T04:00:00Z"));
  // Catch every API request; this suite never reaches a backend or AI provider.
  await page.route(
    /\/(?:api\/|sanctum\/csrf-cookie(?:\?|$))/,
    async (route) => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      const method = request.method();
      requests.push({ path, method });

      if (path === "/sanctum/csrf-cookie")
        return route.fulfill({ status: 204 });
      if (path === "/api/auth/me")
        return route.fulfill(
          options.anonymous
            ? { status: 401, json: { message: "Unauthenticated." } }
            : { json: employee },
        );
      if (path === "/api/auth/login" && method === "POST")
        return route.fulfill({
          status: 422,
          json: { message: "Invalid credentials." },
        });
      if (path === "/api/reports" && method === "POST") {
        const input = request.postDataJSON() as SaveReportInput;
        submissions.push(input);
        if (options.rejectFirstSave && submissions.length === 1)
          return route.fulfill({
            status: 422,
            json: {
              message: "Dữ liệu chưa hợp lệ.",
              errors: { "items.0.result": ["Bổ sung kết quả công việc."] },
            },
          });
        const report: DailyReport = {
          id: 41,
          report_date: businessDate,
          locked_at: today.cutoff_at,
          is_locked: false,
          overall_status: "COMPLETED",
          next_day_plan: input.next_day_plan,
          employee,
          department: null,
          location: null,
          items: input.items.map((item, index) => ({
            content: item.content,
            status: item.status,
            note: item.note,
            evidence_links: item.evidence_links,
            id: index + 1,
            result: item.result ?? "",
            sort_order: index,
          })),
          comments: [],
          comment_count: 0,
          unread_comment_count: 0,
          actions: { can_edit: true, can_comment: true },
          created_at: businessDate + "T04:00:00Z",
          updated_at: businessDate + "T04:00:00Z",
        };
        return route.fulfill({ status: 201, json: { data: report } });
      }
      if (method !== "GET")
        return route.fulfill({
          status: 501,
          json: { message: "Unexpected smoke-test mutation." },
        });

      const json =
        path === "/api/navigation"
          ? { items: ["reports.new", "reports.history"] }
          : path === "/api/workspaces"
            ? {
                workspaces: [{ id: "internal", home: "/", sections: [] }],
              }
            : path === "/api/reports/today"
              ? { data: today }
              : path === "/api/crm/report-draft"
                ? {
                    data: {
                      business_date: businessDate,
                      activities: [],
                      tasks: [],
                    },
                  }
                : {
                    data: [],
                    unread_count: 0,
                    meta: { total: 0, current_page: 1, last_page: 1 },
                  };
      return route.fulfill({ json });
    },
  );
  return { requests, submissions };
}

async function openReport(page: Page) {
  await page.goto("/reports/new");
  await expect(page.locator("#quick-draft-completed")).toBeVisible();
}

test("@smoke protected access redirects to login and rejected login stays anonymous", async ({
  page,
}) => {
  const api = await mockApi(page, { anonymous: true });
  await page.goto("/reports/new");
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.locator("#email")).toBeVisible();
  await page.locator("#email").fill(employee.email);
  await page.locator("#password").fill("Synthetic-smoke-password");
  await page.locator('form button[type="submit"]').click();
  await expect(page.getByRole("alert")).toHaveText(
    "Email hoặc mật khẩu không chính xác.",
  );
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.locator("#email")).toHaveValue(employee.email);
  expect(api.requests.filter(({ method }) => method === "POST")).toEqual([
    { path: "/api/auth/login", method: "POST" },
  ]);
});

test("@smoke employee cannot navigate to or open manager AI", async ({
  page,
}) => {
  const api = await mockApi(page);
  await openReport(page);
  await expect(page.locator('aside a[href="/reports/new"]')).toBeVisible();
  await expect(page.locator('a[href^="/ai/"]')).toHaveCount(0);
  await page.goto("/ai/insights");
  await expect(
    page.getByRole("heading", { name: "Không có quyền truy cập", exact: true }),
  ).toBeVisible();
  await expect(page).toHaveURL(/\/ai\/insights$/);
  expect(
    api.requests.filter(({ path }) => path.startsWith("/api/ai/")),
  ).toEqual([]);
  expect(api.requests.every(({ method }) => method === "GET")).toBe(true);
});

test("@smoke report validation blocks saves and keeps a single work item", async ({
  page,
}) => {
  const api = await mockApi(page);
  await openReport(page);
  await page.locator("#quick-draft-completed").fill("Đăng video");
  const save = page.locator('form button[type="submit"]');
  const result = page.locator('textarea[id^="quick-result-"]');
  await save.click();
  await expect(result).toBeFocused();
  await expect(result).toHaveAttribute("aria-invalid", "true");
  await expect(page.locator("#next-day-plan")).toHaveAttribute(
    "aria-invalid",
    "true",
  );
  await save.click();
  await expect(result).toHaveCount(1);
  await expect(page.locator('textarea[id^="quick-content-"]')).toHaveValue(
    "Đăng video",
  );
  await result.fill("Đã đăng 2 video");
  await save.click();
  await expect(page.locator("#next-day-plan")).toBeFocused();
  await expect(result).toHaveValue("Đã đăng 2 video");
  expect(api.submissions).toHaveLength(0);
});

test("@smoke rejected report keeps its draft and a corrected save succeeds", async ({
  page,
}) => {
  const api = await mockApi(page, { rejectFirstSave: true });
  await openReport(page);
  await page
    .locator("#quick-draft-completed")
    .fill("Đăng video → Đã đăng 2 video");
  await page.locator("#next-day-plan").fill("Chuẩn bị video ngày mai");
  const save = page.locator('form button[type="submit"]');
  await save.click();
  const result = page.locator('textarea[id^="quick-result-"]');
  await expect(result).toBeFocused();
  await expect(result).toHaveAttribute("aria-invalid", "true");
  await expect(
    page.getByText("Bổ sung kết quả công việc.", { exact: true }),
  ).toBeVisible();
  await expect(result).toHaveValue("Đã đăng 2 video");
  await expect(page.locator('textarea[id^="quick-content-"]')).toHaveValue(
    "Đăng video",
  );
  await expect(page.locator("#next-day-plan")).toHaveValue(
    "Chuẩn bị video ngày mai",
  );
  expect(api.submissions).toHaveLength(1);

  await result.fill("Đã đăng 2 video và kiểm tra đường dẫn");
  await save.click();
  await expect(
    page.getByRole("dialog", { name: "Lưu báo cáo thành công", exact: true }),
  ).toBeVisible();
  expect(api.submissions).toHaveLength(2);
  expect(api.submissions[1]).toMatchObject({
    form_version: 3,
    next_day_plan: "Chuẩn bị video ngày mai",
    items: [
      {
        content: "Đăng video",
        result: "Đã đăng 2 video và kiểm tra đường dẫn",
        status: "COMPLETED",
      },
    ],
  });
  expect(api.submissions[1].items).toHaveLength(1);
  expect(api.requests.filter(({ method }) => method !== "GET")).toEqual([
    { path: "/api/reports", method: "POST" },
    { path: "/api/reports", method: "POST" },
  ]);
});
