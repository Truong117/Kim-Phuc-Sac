import { expect, test, type Page } from "@playwright/test";

async function setup(
  page: Page,
  options: {
    denied?: boolean;
    disabled?: boolean;
    failSave?: boolean;
    mailStatus?: string;
  } = {},
) {
  let lead = {
    id: 17,
    code: "TV-000017",
    name: "KHÁCH TEST – KHÔNG LIÊN HỆ",
    phone: "0000000000",
    product_name: "Tư vấn lựa chọn sản phẩm Kim Phục Sắc",
    source: "wordpress_staging",
    assignee: {
      id: 1,
      name: "Quản trị thử nghiệm",
      email: "sales-test@example.test",
    },
    status: "NEW",
    note: "",
    is_test: true,
    mail_status: options.mailStatus ?? "queued",
    created_at: "2026-12-15T09:00:00Z",
    submitted_at: "2026-12-15T08:59:00Z",
    detail_url: "http://127.0.0.1:5177/website-leads/17",
  };
  const notification = {
    id: 4,
    type: "WEBSITE_CONSULTATION",
    title: "[TEST] Có yêu cầu tư vấn mới từ website",
    message: "Yêu cầu TV-000017. Mở hồ sơ để tiếp nhận và tư vấn.",
    actor: null,
    reference: { type: "WEBSITE_LEAD", id: 17 },
    is_read: false,
    read_at: null,
    created_at: "2026-12-15T09:00:00Z",
  };
  let updates = 0;
  let listReads = 0;
  let failSave = options.failSave ?? false;
  await page.route("**/api/**", async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    if (path === "/api/auth/me")
      return route.fulfill({
        json: {
          id: 1,
          name: "Quản trị thử nghiệm",
          email: "sales-test@example.test",
          organization: { id: 1, name: "KPS" },
          department: null,
          location: null,
          role: { name: "Admin" },
        },
      });
    if (path === "/api/workspaces")
      return route.fulfill({
        json: { workspaces: [{ id: "internal", home: "/", sections: [] }] },
      });
    if (path === "/api/navigation")
      return route.fulfill({
        json: { items: options.denied ? [] : ["website-leads"] },
      });
    if (path === "/api/website-leads/capabilities")
      return route.fulfill({
        json: {
          data: {
            enabled: !options.disabled,
            can_view: !options.denied,
            can_manage: !options.denied,
            can_receive: !options.denied,
          },
        },
      });
    if (path === "/api/website-leads") {
      listReads++;
      return route.fulfill({
        json: {
          data: [lead],
          meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
        },
      });
    }
    if (path === "/api/website-leads/17") {
      if (request.method() === "PATCH") {
        updates++;
        if (failSave) {
          failSave = false;
          return route.fulfill({
            status: 503,
            json: { message: "Test outage" },
          });
        }
        lead = { ...lead, ...request.postDataJSON() };
      }
      return route.fulfill({ json: { data: lead } });
    }
    if (path === "/api/notifications/4/read")
      return route.fulfill({
        json: {
          data: {
            ...notification,
            is_read: true,
            read_at: "2026-12-15T09:01:00Z",
          },
        },
      });
    if (path === "/api/notifications")
      return route.fulfill({
        json: {
          data: [notification],
          unread_count: 1,
          meta: { current_page: 1, last_page: 1, total: 1, per_page: 20 },
        },
      });
    return route.fulfill({ json: { data: [] } });
  });
  return {
    updates: () => updates,
    listReads: () => listReads,
    current: () => lead,
  };
}

test("list opens a lead without changing care status", async ({ page }) => {
  const state = await setup(page);
  await page.goto("/website-leads");
  await expect(
    page.getByRole("heading", { name: "KHÁCH TEST – KHÔNG LIÊN HỆ" }),
  ).toBeVisible();
  await page.getByRole("link", { name: "Xem yêu cầu", exact: true }).click();
  await expect(page.getByLabel("Trạng thái tư vấn")).toHaveValue("NEW");
  await expect(
    page.getByText("Đây là yêu cầu kiểm thử.", { exact: false }),
  ).toBeVisible();
  expect(state.updates()).toBe(0);
});

test("bell opens matching lead and only marks notification read", async ({
  page,
}) => {
  const state = await setup(page);
  await page.goto("/website-leads");
  await page.getByRole("button", { name: /Mở thông báo/ }).click();
  await page
    .getByRole("button", { name: /Có yêu cầu tư vấn mới từ website/ })
    .click();
  await expect(page).toHaveURL(/\/website-leads\/17$/);
  await expect(page.getByLabel("Trạng thái tư vấn")).toHaveValue("NEW");
  expect(state.updates()).toBe(0);
});

test("failed save preserves input; explicit retry saves care progress", async ({
  page,
}) => {
  const state = await setup(page, { failSave: true });
  await page.goto("/website-leads/17");
  await page.getByLabel("Trạng thái tư vấn").selectOption("IN_PROGRESS");
  await page.getByLabel("Ghi chú tư vấn").fill("Khách hẹn gọi lại lúc 15 giờ.");
  await page.getByRole("button", { name: "Lưu cập nhật", exact: true }).click();
  await expect(page.getByRole("alert")).toContainText("Chưa lưu được cập nhật");
  await expect(page.getByLabel("Ghi chú tư vấn")).toHaveValue(
    "Khách hẹn gọi lại lúc 15 giờ.",
  );
  await page.getByRole("button", { name: "Lưu cập nhật", exact: true }).click();
  await expect(page.getByRole("status")).toContainText("Đã lưu tiến độ tư vấn");
  expect(state.current().status).toBe("IN_PROGRESS");
  expect(state.updates()).toBe(2);
});

test("unauthorized navigation never fetches customer list", async ({
  page,
}) => {
  const state = await setup(page, { denied: true });
  await page.goto("/website-leads");
  await expect(
    page.getByRole("heading", { name: /không có quyền/i }),
  ).toBeVisible();
  expect(state.listReads()).toBe(0);
  await expect(
    page.getByText("KHÁCH TEST – KHÔNG LIÊN HỆ", { exact: true }),
  ).toHaveCount(0);
});

test("disabled backend explains state and does not read leads", async ({
  page,
}) => {
  const state = await setup(page, { disabled: true });
  await page.goto("/website-leads");
  await expect(
    page.getByText("Chức năng tiếp nhận tư vấn từ website chưa được bật", {
      exact: false,
    }),
  ).toBeVisible();
  expect(state.listReads()).toBe(0);
});

test("375px layout fits customer cards and care form", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await setup(page, { mailStatus: "unknown" });
  await page.goto("/website-leads");
  await expect(
    page.getByText("Cần kiểm tra kết quả", { exact: true }),
  ).toBeVisible();
  await page.getByRole("link", { name: "Xem yêu cầu", exact: true }).click();
  await expect(page.getByLabel("Ghi chú tư vấn")).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= window.innerWidth,
    ),
  ).toBe(true);
  await page.screenshot({
    path: "test-results/website-leads-mobile.png",
    fullPage: true,
  });
});

test("unassigned email is shown as waiting for assignment", async ({
  page,
}) => {
  await setup(page, { mailStatus: "waiting_assignment" });
  await page.goto("/website-leads");
  await expect(page.getByText("Chờ phân công", { exact: true })).toBeVisible();
  await page.screenshot({
    path: "test-results/website-leads-desktop.png",
    fullPage: true,
  });
});
