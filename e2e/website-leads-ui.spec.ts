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
    conflict?: boolean;
    linkedLeads?: {
      id: number;
      code: string;
      status?: string;
      revision?: number;
      can_complete?: boolean;
    }[];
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
  const activities: unknown[] = [];
  let linkedLeads = options.linkedLeads;
  const linked = linkedLeads?.some((item) => item.id === 17);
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
          customer: linked ? customer : null,
          matches: options.match ? [{ ...customer, can_link: true }] : [],
          blocked: false,
          can_create: !linked && !options.match,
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
                ? ["customers", "website-leads", "ai.assistant"]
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
            can_consult: true,
            activities: [],
            contacts: [],
            opportunities: [],
            website_leads:
              linkedLeads ??
              (lead.crm?.customer ? [{ id: lead.id, code: lead.code }] : []),
          },
        },
      });
    if (
      path === "/api/crm/customers/31/activities" &&
      request.method() === "POST"
    ) {
      const body = request.postDataJSON();
      activities.push(body);
      if (body.complete_website_lead_id) {
        if (options.conflict) {
          return route.fulfill({
            status: 409,
            json: { message: "LEAD_CHANGED_RELOAD" },
          });
        }
        if (body.complete_website_lead_id === lead.id)
          lead.status = "COMPLETED";
        linkedLeads = linkedLeads?.map((item) =>
          item.id === body.complete_website_lead_id
            ? { ...item, status: "COMPLETED", can_complete: false }
            : item,
        );
      }
      return route.fulfill({ status: 201, json: { data: { id: 45 } } });
    }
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
    activities,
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

const openLead = {
  id: 17,
  code: "TV-000017",
  status: "NEW",
  revision: 1,
  can_complete: true,
};

async function consultation(page: Page) {
  await page.getByRole("button", { name: "Ghi lượt tư vấn" }).click();
  const dialog = page.getByRole("dialog", { name: "Ghi lượt tư vấn" });
  await dialog.getByLabel("Nội dung hỗ trợ").fill("Tư vấn sản phẩm");
  const result = dialog.getByLabel("Kết quả đã thực hiện");
  await expect(result).toHaveAttribute(
    "placeholder",
    "Nhập kết quả tư vấn và bước tiếp theo (nếu có).",
  );
  await result.fill("Đã hướng dẫn sử dụng");
  return {
    dialog,
    result,
    complete: dialog.getByRole("checkbox", {
      name: /Đồng thời hoàn tất yêu cầu tư vấn/,
    }),
    save: dialog.getByRole("button", { name: "Lưu", exact: true }),
  };
}

test("Sales can save a consultation and complete the linked request in one write", async ({
  page,
}) => {
  const state = await setup(page, {
    crm: true,
    sales: true,
    linkedLeads: [openLead],
  });
  await page.goto("/customers/31");
  const tab = page.getByRole("link", { name: /Yêu cầu tư vấn/ });
  await expect(tab).toContainText("1");
  const { dialog, complete, save } = await consultation(page);
  await expect(complete).not.toBeChecked();
  await expect(dialog).toContainText(openLead.code);
  await complete.check();
  await save.click();
  await expect(dialog).toBeHidden();
  await expect(tab).not.toContainText("1");
  await expect(
    page.getByRole("status").filter({ hasText: openLead.code }),
  ).toBeVisible();
  const reopened = await consultation(page);
  await expect(reopened.complete).toHaveCount(0);
  expect(state.activities).toEqual([
    expect.objectContaining({
      kind: "CONSULTATION",
      complete_website_lead_id: 17,
      expected_lead_revision: 1,
    }),
  ]);
  expect(state.writes).toEqual([]);
});

test("Sales choose a specific open request when several are linked", async ({
  page,
}) => {
  const state = await setup(page, {
    crm: true,
    sales: true,
    linkedLeads: [
      openLead,
      {
        ...openLead,
        id: 18,
        code: "TV-000018",
        status: "IN_PROGRESS",
        revision: 4,
      },
      { ...openLead, id: 19, code: "TV-000019", can_complete: false },
    ],
  });
  await page.goto("/customers/31");
  const { dialog, complete, save } = await consultation(page);
  await complete.check();
  const choice = dialog.getByLabel("Yêu cầu cần hoàn tất");
  await expect(choice).toHaveValue("");
  await save.click();
  await expect(dialog).toBeVisible();
  expect(state.activities).toHaveLength(0);
  await expect(choice.getByRole("option", { name: /TV-000019/ })).toHaveCount(
    0,
  );
  await choice.selectOption("18");
  await save.click();
  await expect(dialog).toBeHidden();
  expect(state.activities).toEqual([
    expect.objectContaining({
      complete_website_lead_id: 18,
      expected_lead_revision: 4,
    }),
  ]);
  expect(state.writes).toEqual([]);
});

test("Closed, read-only and legacy links do not offer completion", async ({
  page,
}) => {
  await setup(page, {
    crm: true,
    sales: true,
    linkedLeads: [
      { ...openLead, status: "COMPLETED", can_complete: false },
      {
        ...openLead,
        id: 18,
        code: "TV-000018",
        status: "NO_INTEREST",
        can_complete: false,
      },
      { ...openLead, id: 19, code: "TV-000019", can_complete: false },
      { id: 20, code: "TV-000020" },
    ],
  });
  await page.goto("/customers/31");
  const { complete } = await consultation(page);
  await expect(complete).toHaveCount(0);
});

test("A stale request preserves the consultation and can be unchecked to save only CRM", async ({
  page,
}) => {
  const state = await setup(page, {
    crm: true,
    sales: true,
    linkedLeads: [openLead],
    conflict: true,
  });
  await page.goto("/customers/31");
  const { dialog, result, complete, save } = await consultation(page);
  await complete.check();
  await save.click();
  await expect(dialog.getByRole("alert")).toContainText(/tải lại/i);
  await expect(result).toHaveValue("Đã hướng dẫn sử dụng");
  await complete.uncheck();
  await save.click();
  await expect(dialog).toBeHidden();
  expect(state.activities).toHaveLength(2);
  expect(state.activities[1]).not.toHaveProperty("complete_website_lead_id");
  expect(state.activities[1]).not.toHaveProperty("expected_lead_revision");
  expect(state.writes).toEqual([]);
});

test("KPS assistant preserves filters, keeps text private and rechecks moved leads", async ({
  page,
}) => {
  const state = await setup(page, { crm: true, sales: true });
  const calls: string[] = [];
  let moved = false;
  await page.route("**/api/assistant*", async (route) => {
    const url = new URL(route.request().url());
    calls.push(url.search);
    expect(route.request().method()).toBe("GET");
    await route.fulfill({
      json: {
        topics: ["leads", "care", "today", "report", "help"],
        department: "Kinh doanh",
        organization: false,
        at: "2026-12-18T09:15:00+07:00",
        result: url.searchParams.has("topic")
          ? {
              total: moved ? 0 : 1,
              pages: 1,
              rows: moved
                ? []
                : [
                    {
                      label: "TV-000124",
                      detail: "Kem chống nắng · 08:35",
                      to: "/website-leads/124",
                    },
                  ],
            }
          : undefined,
      },
    });
  });
  await page.goto("/website-leads");
  const launch = page.getByRole("button", { name: "Mở trợ lý KPS" });
  await launch.click();
  const dialog = page.getByRole("dialog", { name: "Trợ lý KPS" });
  const input = dialog.getByRole("textbox", { name: "Nhập câu hỏi" });
  await expect(dialog.getByText("Phiếu mới của tôi")).toBeVisible();
  await input.fill("gửi mail cho a@example.test");
  await input.press("Enter");
  await expect(dialog.getByText(/Hãy bỏ thông tin/)).toBeVisible();
  await input.fill("khach hom nay");
  await input.press("Enter");
  await expect(dialog.getByText(/Bạn muốn xem phiếu mới/)).toBeVisible();
  await input.fill("phieu moi");
  await input.press("Enter");
  await expect(dialog.getByText("TV-000124")).toBeVisible();
  for (const width of [320, 375, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 770 });
    expect(
      await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
  }
  await page.keyboard.press("Escape");
  await expect(launch).toBeFocused();
  await launch.click();
  await expect(dialog.getByText("TV-000124")).toBeVisible();
  await dialog.getByRole("button", { name: "Mở rộng" }).click();
  await expect(page).toHaveURL(/ai\/assistant$/);
  const assistant = page.getByRole("region", { name: "Trợ lý KPS" });
  const lead = assistant.getByRole("button", { name: /TV-000124/ });
  await expect(lead).toBeVisible();
  moved = true;
  await lead.click();
  await expect(assistant.getByText(/Danh sách vừa thay đổi/)).toBeVisible();
  await expect(lead).toHaveCount(0);
  expect(calls.every((q) => !q || q === "?topic=leads")).toBe(true);
  expect(state.writes).toHaveLength(0);
});

test("KPS assistant V2 requires opt-in, explicit confirmation and a fresh copy check", async ({
  page,
}, testInfo) => {
  const state = await setup(page, { crm: true });
  const token = "a".repeat(64);
  const copy = "b".repeat(64);
  const expires_at = new Date(Date.now() + 900000).toISOString();
  let generated = 0;
  let verified = 0;
  let revoked = false;
  let intentCalls = 0;
  await page.route("**/api/assistant**", async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname === "/api/assistant") {
      const progress = url.searchParams.get("topic") === "progress";
      return route.fulfill({
        json: {
          topics: ["progress", "history", "unassigned", "help"],
          organization: true,
          department: null,
          at: "2026-12-28T15:00:00+07:00",
          ai: revoked
            ? undefined
            : {
                enabled: true,
                intent: true,
                drafts: ["meeting"],
                remaining: 10,
                draftsRemaining: 3,
              },
          result: progress
            ? {
                working: true,
                cutoff: "2026-12-28T23:00:00+07:00",
                to: "/",
                counts: { submitted: 7, expected: 9, missing: 2 },
                rows: [
                  { label: "Kinh doanh", detail: "3/4" },
                  { label: "Marketing", detail: "2/3" },
                  { label: "Văn phòng", detail: "2/2" },
                ],
              }
            : undefined,
        },
      });
    }
    const body = request.postDataJSON();
    expect(request.method()).toBe("POST");
    if (url.pathname === "/api/assistant/intent") {
      intentCalls++;
      expect(body.consent).toBe(true);
      return route.fulfill({
        json: { assisted: true, query: { topic: "progress" } },
      });
    }
    if (url.pathname === "/api/assistant/preview") {
      expect(body).toEqual({ type: "meeting", cutoff: true });
      return route.fulfill({
        json: {
          token,
          expires_at,
          facts: ["Toàn công ty · Đã lưu 7/9", "Chưa lưu 2", "Giờ khóa 23:00"],
        },
      });
    }
    if (url.pathname === "/api/assistant/draft") {
      expect(body).toEqual({
        token,
        consent: true,
        requestId: expect.any(String),
      });
      generated++;
      return route.fulfill({
        json: {
          token: copy,
          expires_at,
          lines: [
            "Đã có 7/9 người lưu báo cáo.",
            "Còn 2 người chưa lưu.",
            "Đề nghị kiểm tra lại trước 23:00.",
          ],
        },
      });
    }
    expect(url.pathname).toBe("/api/assistant/verify");
    expect(body).toEqual({ token: copy });
    verified++;
    revoked = true;
    return route.fulfill({ status: 403, json: { message: "Forbidden" } });
  });
  await page.setViewportSize({ width: 1440, height: 945 });
  await page.goto("/ai/assistant");
  const chat = page.getByRole("region", { name: "Trợ lý KPS" });
  const toggle = chat.getByRole("switch", { name: "Hỗ trợ AI" });
  await expect(toggle).toHaveAttribute("aria-checked", "false");
  const input = chat.getByRole("textbox", { name: "Nhập câu hỏi" });
  await input.fill("Đã đủ quân số chưa?");
  await input.press("Enter");
  await expect(chat.getByText(/Trợ lý chỉ hỗ trợ/)).toBeVisible();
  expect(intentCalls).toBe(0);
  await toggle.click();
  await chat.getByRole("button", { name: "Bật hỗ trợ AI" }).click();
  await input.fill("Đã đủ quân số chưa?");
  await input.press("Enter");
  const button = chat.getByRole("button", { name: "Soạn nháp giao ban" });
  await expect(button).toBeVisible();
  expect(intentCalls).toBe(1);
  await expect(
    chat.getByText("Marketing").filter({ visible: true }),
  ).toHaveCount(1);
  await page.screenshot({ path: testInfo.outputPath("desktop.png") });
  await page.setViewportSize({ width: 390, height: 844 });
  await button.click();
  await expect(chat.getByText("Toàn công ty · Đã lưu 7/9")).toBeVisible();
  expect(generated).toBe(0);
  expect(await chat.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(
    true,
  );
  await page.screenshot({ path: testInfo.outputPath("preview.png") });
  await chat.getByRole("button", { name: "Tạo bản nháp" }).click();
  await expect(chat.getByText("AI soạn", { exact: true })).toBeVisible();
  await expect(chat.getByText("Chưa lưu", { exact: true })).toBeVisible();
  expect(generated).toBe(1);
  await page.screenshot({ path: testInfo.outputPath("draft.png") });
  await chat.getByRole("button", { name: "Sao chép", exact: true }).click();
  await expect(chat.getByText("AI soạn", { exact: true })).toHaveCount(0);
  expect(verified).toBe(1);
  await expect(toggle).toHaveCount(0);
  expect(state.writes).toHaveLength(0);
});

test("The assistant launcher leaves the linked profile accessible at its scroll position", async ({
  page,
}) => {
  await page.setViewportSize({ width: 1276, height: 670 });
  await setup(page, {
    crm: true,
    sales: true,
    linkedLeads: [openLead],
    mailStatus: "accepted",
  });
  await page.goto("/website-leads/17");
  const link = page.getByRole("link", { name: "Xem hồ sơ" });
  const launcher = page.getByRole("button", { name: "Mở trợ lý KPS" });
  await expect(link).toBeVisible();
  await expect(launcher).toBeVisible();
  const box = await launcher.boundingBox();
  if (!box) throw Error("Assistant launcher has no bounds");
  const overlaps = await link.evaluate((element, bubble) => {
    const before = element.getBoundingClientRect();
    window.scrollBy({
      top: before.top + before.height / 2 - bubble.y - bubble.height / 2,
      behavior: "instant",
    });
    const rect = element.getBoundingClientRect();
    return (
      rect.right > bubble.x &&
      rect.left < bubble.x + bubble.width &&
      rect.bottom > bubble.y &&
      rect.top < bubble.y + bubble.height
    );
  }, box);
  expect(overlaps).toBe(false);
  await link.click();
  await expect(page).toHaveURL(/\/customers\/31$/);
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
