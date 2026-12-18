import { expect, test, type Page } from "@playwright/test";

async function setup(
  page: Page,
  options: {
    denied?: boolean;
    disabled?: boolean;
    failSave?: boolean;
    mailStatus?: string;
    sales?: boolean;
    crm?: boolean;
    match?: boolean;
    crmOnly?: boolean;
  } = {},
) {
  const customer = { id: 31, code: "KH-31", name: "Khách mẫu" };
  const colleague = {
    id: 2,
    name: "Sale thử nghiệm",
    email: "sale2@example.test",
  };
  const requests: string[] = [];
  const writes: unknown[] = [];
  let lead = {
    id: 17,
    code: "TV-000017",
    name: "KHÁCH TEST – KHÔNG LIÊN HỆ",
    phone: "0000000000",
    product_name: "Tư vấn lựa chọn sản phẩm Kim Phục Sắc",
    source: "wordpress_staging",
    revision: 1,
    crm: options.crm
      ? {
          customer: null as typeof customer | null,
          matches: options.match ? [{ ...customer, can_link: true }] : [],
          blocked: false,
          can_create: !options.match,
        }
      : undefined,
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
    const url = new URL(request.url());
    const path = url.pathname;
    requests.push(path + url.search);
    if (request.method() !== "GET" && path.startsWith("/api/website-leads"))
      writes.push(request.postDataJSON());
    if (path === "/api/auth/me")
      return route.fulfill({
        json: {
          id: 1,
          name: "Quản trị thử nghiệm",
          email: "sales-test@example.test",
          organization: { id: 1, name: "KPS" },
          department: null,
          location: null,
          role: { name: options.sales ? "Sale" : "Admin" },
        },
      });
    if (path === "/api/workspaces")
      return route.fulfill({
        json: { workspaces: [{ id: "internal", home: "/", sections: [] }] },
      });
    if (path === "/api/navigation")
      return route.fulfill({
        json: {
          items: options.denied
            ? []
            : options.crmOnly
              ? ["customers"]
              : options.crm
                ? ["customers", "website-leads"]
                : ["website-leads"],
        },
      });
    if (path === "/api/crm/capabilities")
      return route.fulfill({
        json: {
          data: {
            enabled: true,
            ready: true,
            prefer_assigned: !!options.sales,
            can_create: true,
            business_date: "2026-12-18",
          },
        },
      });
    if (path === "/api/crm/customers")
      return route.fulfill({
        json: {
          data: { data: [customer], current_page: 1, last_page: 1, total: 1 },
        },
      });
    if (path === "/api/crm/customers/31")
      return route.fulfill({
        json: {
          data: {
            ...customer,
            activities: [],
            contacts: [],
            opportunities: [],
            website_leads: lead.crm?.customer
              ? [{ id: lead.id, code: lead.code }]
              : [],
          },
        },
      });
    if (path === "/api/website-leads/capabilities")
      return route.fulfill({
        json: {
          data: {
            enabled: !options.disabled,
            can_view: !options.denied,
            can_manage: !options.denied && !options.sales,
            new_count: lead.status === "NEW" ? 1 : 0,
            workflow_ready: true,
            assignees: options.sales ? [] : [lead.assignee, colleague],
            can_receive: !options.denied,
          },
        },
      });
    if (path === "/api/website-leads") {
      listReads++;
      const rows = url.searchParams.get("q") === "empty" ? [] : [lead];
      return route.fulfill({
        json: {
          data: rows,
          meta: {
            current_page: 1,
            last_page: 1,
            per_page: 5,
            total: rows.length,
            new_count: lead.status === "NEW" ? 1 : 0,
          },
        },
      });
    }
    if (
      path === "/api/website-leads/17/customer" &&
      request.method() === "POST" &&
      lead.crm
    ) {
      lead.crm = { ...lead.crm, customer, can_create: false, matches: [] };
      lead.revision++;
      return route.fulfill({ json: { data: lead } });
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
        const body = request.postDataJSON();
        lead = {
          ...lead,
          ...(body.assignee_user_id ? { assignee: colleague } : body),
          revision: lead.revision + 1,
        };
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
    requests,
    writes,
  };
}

test("list opens a lead without changing care status", async ({ page }) => {
  const state = await setup(page);
  await page.goto("/website-leads");
  await expect(
    page.getByRole("heading", { name: "KHÁCH TEST – KHÔNG LIÊN HỆ" }),
  ).toBeVisible();
  await page.getByRole("link", { name: /Xem yêu cầu TV-000017/ }).click();
  await expect(page).toHaveURL(/\/website-leads\/17$/);
  await expect(page.getByLabel("Trạng thái tư vấn")).toHaveValue("NEW");
  await expect(
    page.getByText("Đây là yêu cầu kiểm thử.", { exact: false }),
  ).toBeVisible();
  expect(state.updates()).toBe(0);
});

test("bell opens matching lead and only marks notification read", async ({
  page,
}) => {
  const renderErrors: string[] = [];
  page.on("console", (message) => {
    if (
      message.type() === "error" &&
      message.text().includes("Cannot update a component")
    )
      renderErrors.push(message.text());
  });
  const state = await setup(page);
  await page.goto("/website-leads");
  await page.getByRole("button", { name: /Mở thông báo/ }).click();
  await page
    .getByRole("button", { name: /Có yêu cầu tư vấn mới từ website/ })
    .click();
  await expect(page).toHaveURL(/\/website-leads\/17$/);
  await expect(page.getByLabel("Trạng thái tư vấn")).toHaveValue("NEW");
  expect(renderErrors).toEqual([]);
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
  await page.getByRole("link", { name: /Xem yêu cầu TV-000017/ }).click();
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
  await page.getByRole("link", { name: /Danh sách yêu cầu/ }).click();
  await expect(
    page.getByRole("link", { name: /Xem yêu cầu TV-000017/ }),
  ).toBeVisible();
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

test("manager sees one sidebar entry, filters and reassigns without resending", async ({
  page,
}) => {
  const state = await setup(page, { crm: true, mailStatus: "accepted" });
  await page.goto("/customers");
  await expect(
    page.locator("aside").getByText("Yêu cầu từ website"),
  ).toHaveCount(0);
  await expect(
    page
      .locator("aside")
      .getByRole("link", { name: "Khách hàng", exact: true }),
  ).toHaveCount(1);
  const requests = page.getByRole("link", { name: /Yêu cầu tư vấn/ });
  await expect(requests).toContainText("1");
  await requests.click();
  await expect(requests).toHaveAttribute("aria-current", "page");
  await page.getByLabel("Lọc theo trạng thái").selectOption("NEW");
  await page.getByLabel("Lọc theo người phụ trách").selectOption("0");
  await page.getByPlaceholder("Tìm tên, SĐT hoặc mã yêu cầu").fill("empty");
  await expect(
    page.getByText("Không có yêu cầu phù hợp với bộ lọc."),
  ).toBeVisible();
  expect(state.requests).toContain(
    "/api/website-leads?page=1&q=empty&status=NEW&assignee_id=0",
  );
  await page.getByRole("button", { name: "Xóa bộ lọc" }).click();
  await expect(
    page.getByPlaceholder("Tìm tên, SĐT hoặc mã yêu cầu"),
  ).toHaveValue("");
  await page.getByRole("button", { name: "Thay đổi", exact: true }).click();
  await page.getByLabel("Người phụ trách mới").selectOption("2");
  await page.getByRole("button", { name: "Xác nhận", exact: true }).click();
  await expect(
    page.getByRole("definition").filter({ hasText: "Sale thử nghiệm" }),
  ).toBeVisible();
  expect(state.writes).toEqual([{ assignee_user_id: 2, expected_revision: 1 }]);
  expect(state.requests.some((p) => p.includes("gmail"))).toBe(false);
});

test("sales see assigned requests and can explicitly link a matching customer in both directions", async ({
  page,
}) => {
  const state = await setup(page, {
    crm: true,
    sales: true,
    match: true,
    mailStatus: "accepted",
  });
  await page.goto("/website-leads/17");
  await expect(page.getByText(/Được giao cho tôi/)).toBeVisible();
  await expect(page.getByLabel("Lọc theo người phụ trách")).toHaveCount(0);
  await expect(
    page.getByRole("button", { name: "Thay đổi", exact: true }),
  ).toHaveCount(0);
  await expect(
    page.getByRole("button", { name: "Tạo hồ sơ khách hàng" }),
  ).toHaveCount(0);
  await page.getByRole("button", { name: /Liên kết hồ sơ/ }).click();
  expect(state.writes).toHaveLength(0);
  await page.getByRole("button", { name: "Xác nhận liên kết" }).click();
  await page.getByRole("link", { name: "Xem hồ sơ" }).click();
  await expect(page).toHaveURL(/\/customers\/31$/);
  await page.getByRole("link", { name: "Xem yêu cầu TV-000017" }).click();
  await expect(page).toHaveURL(/\/website-leads\/17$/);
  expect(state.writes).toEqual([{ customer_id: 31, expected_revision: 1 }]);
});

test("sales create once, then save progress and refresh the badge", async ({
  page,
}) => {
  const state = await setup(page, {
    crm: true,
    sales: true,
    mailStatus: "accepted",
  });
  await page.goto("/website-leads");
  await page.getByRole("button", { name: "Tạo hồ sơ khách hàng" }).click();
  await page.getByLabel("Họ và tên").fill("Khách mẫu");
  await page.getByRole("button", { name: "Tạo và liên kết" }).click();
  await expect(page.getByRole("link", { name: "Xem hồ sơ" })).toBeVisible();
  await page.getByLabel("Trạng thái tư vấn").selectOption("IN_PROGRESS");
  await page.getByRole("button", { name: "Lưu cập nhật" }).click();
  await expect(
    page.getByRole("link", { name: /Yêu cầu tư vấn/ }),
  ).not.toContainText("1");
  expect(state.writes).toEqual([
    { name: "Khách mẫu", expected_revision: 1 },
    { status: "IN_PROGRESS", note: "", expected_revision: 2 },
  ]);
});

test("CRM-only accounts do not request lead data", async ({ page }) => {
  const state = await setup(page, { crmOnly: true });
  await page.goto("/customers");
  await expect(page.getByRole("heading", { name: "Khách mẫu" })).toBeVisible();
  await expect(page.getByRole("link", { name: /Yêu cầu tư vấn/ })).toHaveCount(
    0,
  );
  expect(state.requests.some((p) => p.startsWith("/api/website-leads"))).toBe(
    false,
  );
});

test("mobile sales start on assigned customers, can use the shared directory and open a consultation", async ({
  page,
}) => {
  await page.setViewportSize({ width: 320, height: 760 });
  const state = await setup(page, {
    crm: true,
    sales: true,
    match: true,
    mailStatus: "accepted",
  });
  await page.goto("/customers");
  await expect(page.getByLabel("Phạm vi khách hàng")).toHaveValue("mine");
  await expect(page.getByRole("link", { name: /Khách mẫu/ })).toBeVisible();
  expect(
    state.requests.some(
      (url) => url.startsWith("/api/crm/customers?") && url.includes("mine=1"),
    ),
  ).toBe(true);
  await page.getByLabel("Phạm vi khách hàng").selectOption("shared");
  await page.getByRole("link", { name: /Khách mẫu/ }).click();
  await expect(page.getByRole("heading", { name: "Khách mẫu" })).toBeVisible();
  await page.getByRole("link", { name: /← Danh sách khách hàng/ }).click();
  await expect(page.getByLabel("Phạm vi khách hàng")).toHaveValue("shared");
  await page.getByRole("link", { name: /Yêu cầu tư vấn/ }).click();
  await page.getByRole("link", { name: /Xem yêu cầu TV-000017/ }).click();
  await expect(
    page.getByRole("button", { name: /Liên kết hồ sơ/ }),
  ).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= window.innerWidth,
    ),
  ).toBe(true);
  expect(state.writes).toHaveLength(0);
});
