import { expect, test, type Page } from "@playwright/test";
import type {
  AutomationCycle,
  AutomationPage,
  AutomationRecipient,
} from "../src/types/reportAutomation";

const counts = { total: 2, accepted: 1, pending: 0, skipped: 1, attention: 0 };
const cycle: AutomationCycle = {
  id: 101,
  kind: "weekly",
  start_date: "2026-11-15",
  end_date: "2026-11-21",
  actor: { id: "1", name: "Tài khoản tự động" },
  analysis_id: 202,
  mail_analysis_id: 201,
  mail_frozen_at: "2026-11-22T01:02:00Z",
  ai_status: "partial",
  mail_status: "expired",
  error_code: "REPORT_AUTOMATION_AI_REQUIRES_REVIEW",
  company: counts,
  personal: { total: 23, accepted: 20, pending: 0, skipped: 3, attention: 0 },
  due_at: "2026-11-21T17:00:00Z",
  mail_due_at: "2026-11-22T01:00:00Z",
  expires_at: "2026-11-28T17:00:00Z",
  source_closes_at: "2026-11-21T17:00:00Z",
  next_check_at: "2026-11-22T01:05:00Z",
  finalized_at: null,
  updated_at: "2026-11-22T01:03:00Z",
};
const allCycles: AutomationCycle[] = [
  cycle,
  ...Array.from({ length: 6 }, (_, index) => ({
    ...cycle,
    id: 102 + index,
    kind: index === 0 ? ("weekly" as const) : ("daily" as const),
    ai_status: "completed" as const,
    mail_status: "accepted" as const,
    error_code: null,
    company: { ...counts, accepted: 2, skipped: 0 },
    personal: index === 0 ? cycle.personal : null,
  })),
];

async function setup(
  page: Page,
  options: {
    canView?: boolean;
    open?: boolean;
    setupRequired?: boolean;
    forbidden?: boolean;
    delayCompany?: boolean;
  } = {},
) {
  const calls: { path: string; method: string; params: URLSearchParams }[] = [];
  let failNext = false;
  let releaseCompany: (() => void) | null = null;
  await page.route(/https:\/\/fonts\.(googleapis|gstatic)\.com\//, (route) =>
    route.abort(),
  );
  await page.route("**/api/**", async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const path = url.pathname;
    calls.push({ path, method: request.method(), params: url.searchParams });
    if (path === "/api/auth/me")
      return route.fulfill({
        json: {
          id: 1,
          name: "Trợ lý",
          email: "assistant@example.test",
          organization: { id: 1, name: "KPS" },
          role: { name: "Trợ lý" },
          department: null,
          location: null,
        },
      });
    if (path === "/api/workspaces")
      return route.fulfill({
        json: { workspaces: [{ id: "internal", home: "/", sections: [] }] },
      });
    if (path === "/api/navigation")
      return route.fulfill({ json: { items: ["integrations"] } });
    if (path === "/api/integrations/mail/capabilities")
      return route.fulfill({
        json: { can_view: options.canView !== false, can_configure: false },
      });
    if (path === "/api/integrations/mail")
      return route.fulfill({
        json: {
          data: {
            enabled: false,
            configured: false,
            schema_ready: true,
            send_enabled: false,
            expected_email: "kimphucsac@gmail.com",
            status: "disabled",
            email: null,
            connected_at: null,
            from_name: "Kim Phục Sắc - Nội bộ",
            history: [],
          },
          actions: { can_configure: false },
        },
      });
    if (path === "/api/integrations/mail/recipients")
      return route.fulfill({ json: { data: [] } });
    if (path === "/api/integrations/mail/automation") {
      if (options.forbidden)
        return route.fulfill({ status: 403, json: { message: "Forbidden" } });
      if (failNext) {
        failNext = false;
        return route.fulfill({ status: 500, json: { message: "Unavailable" } });
      }
      const filtered = allCycles.filter(
        (item) =>
          ["all", null, item.kind].includes(url.searchParams.get("kind")) &&
          ["all", null, item.ai_status].includes(
            url.searchParams.get("ai_status"),
          ) &&
          ["all", null, item.mail_status].includes(
            url.searchParams.get("mail_status"),
          ),
      );
      const last = Math.max(1, Math.ceil(filtered.length / 5));
      const current = Math.min(Number(url.searchParams.get("page") || 1), last);
      const data: AutomationPage = {
        schema_ready: !options.setupRequired,
        personal_schema_ready: true,
        as_of: "2026-12-09T03:00:00Z",
        timezone: "Asia/Ho_Chi_Minh",
        automation_enabled: false,
        company_mail_enabled: false,
        personal_mail_enabled: false,
        scheduler_mode: "off",
        cycles: filtered.slice((current - 1) * 5, current * 5),
        summary: {
          total: filtered.length,
          ai_attention: filtered.filter((item) => item.ai_status === "partial")
            .length,
          mail_attention: 0,
          expired: filtered.filter((item) => item.mail_status === "expired")
            .length,
        },
        meta: {
          total: filtered.length,
          page: current,
          last_page: last,
          per_page: 5,
        },
      };
      return route.fulfill({ json: { data } });
    }
    if (/^\/api\/integrations\/mail\/automation\/\d+\/recipients$/.test(path)) {
      const personal = url.searchParams.get("audience") === "personal";
      if (options.delayCompany && !personal)
        await new Promise<void>((resolve) => {
          releaseCompany = resolve;
        });
      const current = Number(url.searchParams.get("page") || 1);
      const total = personal ? 23 : 2;
      const rows: AutomationRecipient[] = Array.from(
        { length: personal ? (current === 1 ? 20 : 3) : 2 },
        (_, index) => ({
          id: (current - 1) * 20 + index + 1,
          user_id: String(index + 2),
          name: `${personal ? "Cá nhân" : "Công ty"} ${index + 1 + (current - 1) * 20}`,
          email: `recipient-${index}@example.test`,
          email_source: index === 0 ? "snapshot" : "current",
          status: index === 0 ? "accepted" : "skipped",
          error_code:
            index === 0
              ? null
              : personal
                ? "PERSONAL_MAIL_UNVERIFIED"
                : "REPORT_AUTOMATION_MAIL_EXPIRED",
          message_id: index === 0 ? "message-1" : null,
          created_at: "2026-11-22T01:00:00Z",
          updated_at: "2026-11-22T01:02:00Z",
          accepted_at: index === 0 ? "2026-11-22T01:02:00Z" : null,
          started_at: null,
        }),
      );
      return route
        .fulfill({
          json: {
            data: {
              schema_ready: true,
              recipients: rows,
              meta: {
                total,
                page: current,
                per_page: 20,
                last_page: personal ? 2 : 1,
              },
            },
          },
        })
        .catch(() => {});
    }
    if (
      path.startsWith("/api/integrations/mail/") ||
      path.startsWith("/api/ai/")
    )
      throw new Error(`Unexpected request ${request.method()} ${path}`);
    if (path === "/api/integrations")
      return route.fulfill({
        json: { data: [], actions: { can_manage: false } },
      });
    return route.fulfill({
      json: {
        data: [],
        unread_count: 0,
        meta: { total: 0, current_page: 1, last_page: 1 },
      },
    });
  });
  await page.goto("/integrations", { waitUntil: "domcontentloaded" });
  if (options.canView !== false) {
    await page.getByRole("tab", { name: "Mail", exact: true }).click();
    if (options.open !== false)
      await page
        .getByRole("button", { name: "Theo dõi báo cáo tự động", exact: true })
        .click();
  }
  return {
    calls,
    failNext: () => {
      failNext = true;
    },
    companyWaiting: () => releaseCompany !== null,
    releaseCompany: () => releaseCompany?.(),
  };
}

const monitor = (page: Page) =>
  page.getByRole("region", { name: "Theo dõi báo cáo tự động", exact: true });
const assertReadOnly = (calls: { path: string; method: string }[]) =>
  expect(
    calls.filter(
      (call) => call.method !== "GET" || call.path.startsWith("/api/ai/"),
    ),
  ).toEqual([]);

test("monitor loads on demand even with automation/mail disabled and distinguishes expiry, live stages and frozen mail", async ({
  page,
}) => {
  const api = await setup(page, { open: false });
  expect(
    api.calls.filter((call) => call.path.endsWith("/automation")),
  ).toHaveLength(0);
  await page
    .getByRole("button", { name: "Theo dõi báo cáo tự động", exact: true })
    .click();
  const panel = monitor(page);
  await expect(panel.getByRole("article")).toHaveCount(5);
  await expect(panel).toContainText("AI tự động: Tắt");
  const first = panel.getByRole("article").first();
  await expect(first).toContainText("Hoàn tất một phần");
  await expect(first).toContainText("Quá hạn gửi");
  await expect(first).toContainText("Tài khoản tự động");
  await expect(first).toContainText("08:00 22/11/26");
  await first.getByText("Thông tin xử lý", { exact: true }).click();
  await expect(first).toContainText("Mã phân tích AI liên kết: 202");
  await expect(first).toContainText("Mã AI dùng chốt nội dung mail: 201");
  await panel.screenshot({
    path: "test-results/report-automation-desktop.png",
  });
  await expect(
    panel.getByLabel("Tổng số kỳ trong bộ lọc").locator("dd").first(),
  ).toHaveText("7");
  expect(
    api.calls.filter(
      (call) =>
        call.path.endsWith("/recipients") && call.path.includes("/automation/"),
    ),
  ).toHaveLength(0);
  await expect(
    page.getByRole("button", {
      name: "Gửi thử mail nhắc báo cáo",
      exact: true,
    }),
  ).toHaveCount(0);
  assertReadOnly(api.calls);
});

test("filtering is explicit, period and recipient paging read only, and no polling occurs", async ({
  page,
}) => {
  const api = await setup(page);
  const panel = monitor(page);
  await expect(panel.getByRole("article")).toHaveCount(5);
  await panel
    .getByRole("navigation", { name: "Phân trang kỳ báo cáo tự động" })
    .getByRole("button", { name: "Tiếp", exact: true })
    .click();
  await expect(panel.getByRole("article")).toHaveCount(2);
  const reads = api.calls.filter((call) =>
    call.path.endsWith("/automation"),
  ).length;
  await panel
    .getByLabel("Loại báo cáo", { exact: true })
    .selectOption("weekly");
  expect(
    api.calls.filter((call) => call.path.endsWith("/automation")).length,
  ).toBe(reads);
  await panel
    .getByRole("button", { name: "Áp dụng bộ lọc", exact: true })
    .click();
  await expect(panel.getByRole("article")).toHaveCount(2);
  await expect(
    panel.getByRole("navigation", { name: "Phân trang kỳ báo cáo tự động" }),
  ).toContainText("1–2 / 2");
  expect(
    api.calls
      .filter((call) => call.path.endsWith("/automation"))
      .at(-1)
      ?.params.get("page"),
  ).toBe("1");
  await panel
    .getByLabel("Trạng thái AI", { exact: true })
    .selectOption("failed");
  await panel
    .getByRole("button", { name: "Áp dụng bộ lọc", exact: true })
    .click();
  await expect(panel).toContainText(
    "Chưa có kỳ báo cáo được lưu khớp bộ lọc này.",
  );
  await expect(panel.getByRole("article")).toHaveCount(0);
  await panel.getByRole("button", { name: /^Từ ngày kết thúc kỳ:/ }).click();
  await expect(page.getByRole("dialog")).toBeVisible();
  await page.keyboard.press("Escape");
  assertReadOnly(api.calls);
});

test("recipient details show skipped rows without mail, separate personal sends and bound the list to twenty", async ({
  page,
}) => {
  const api = await setup(page);
  await monitor(page)
    .getByRole("button", { name: "Xem người nhận", exact: true })
    .first()
    .click();
  const dialog = page.getByRole("dialog", {
    name: "Kết quả gửi theo người nhận",
  });
  await expect(dialog.getByRole("listitem")).toHaveCount(2);
  await expect(dialog).toContainText("Chưa có thư liên kết hợp lệ");
  await expect(dialog).toContainText(
    "Đã bỏ qua vì đã hết ngày hoặc tuần được phép gửi báo cáo tự động.",
  );
  await dialog
    .getByRole("button", { name: "Mail tuần cá nhân", exact: true })
    .click();
  await expect(dialog.getByRole("listitem")).toHaveCount(20);
  await expect(dialog).toContainText(
    "Người nhận chưa xác nhận email nhận báo cáo.",
  );
  await dialog
    .getByRole("navigation", { name: "Phân trang người nhận báo cáo" })
    .getByRole("button", { name: "Tiếp", exact: true })
    .click();
  await expect(dialog.getByRole("listitem")).toHaveCount(3);
  await expect(dialog).toContainText("Cá nhân 21");
  await page.keyboard.press("Escape");
  await expect(dialog).toHaveCount(0);
  assertReadOnly(api.calls);
});

test("late responses cannot replace the selected audience and closing cancels reads", async ({
  page,
}) => {
  const api = await setup(page, { delayCompany: true });
  await monitor(page)
    .getByRole("button", { name: "Xem người nhận", exact: true })
    .first()
    .click();
  await expect.poll(api.companyWaiting).toBe(true);
  const dialog = page.getByRole("dialog", {
    name: "Kết quả gửi theo người nhận",
  });
  await dialog
    .getByRole("button", { name: "Mail tuần cá nhân", exact: true })
    .click();
  await expect(dialog.getByRole("listitem")).toHaveCount(20);
  api.releaseCompany();
  await expect(
    dialog.getByRole("button", { name: "Mail tuần cá nhân", exact: true }),
  ).toHaveAttribute("aria-pressed", "true");
  await expect(dialog).not.toContainText("Công ty 1");
  await page.keyboard.press("Escape");
  assertReadOnly(api.calls);
});

test("read errors hide stale rows and reload recovers without sends", async ({
  page,
}) => {
  const api = await setup(page);
  const panel = monitor(page);
  await expect(panel.getByRole("article")).toHaveCount(5);
  api.failNext();
  await panel
    .getByRole("button", { name: "Tải lại theo dõi", exact: true })
    .click();
  await expect(panel.getByRole("alert")).toContainText(
    "Không tải được dữ liệu theo dõi",
  );
  await expect(panel.getByRole("article")).toHaveCount(0);
  await panel
    .getByRole("button", { name: "Tải lại theo dõi", exact: true })
    .first()
    .click();
  await expect(panel.getByRole("article")).toHaveCount(5);
  assertReadOnly(api.calls);
});

test("people without Mail access cannot discover or read the monitor", async ({
  page,
}) => {
  const api = await setup(page, { canView: false });
  await expect(
    page.getByRole("tab", { name: "Mail", exact: true }),
  ).toHaveCount(0);
  expect(api.calls.some((call) => call.path.includes("/mail/automation"))).toBe(
    false,
  );
});

for (const kind of ["setupRequired", "forbidden"] as const) {
  test(`${kind}: no stale rows or extra action is shown`, async ({ page }) => {
    const api = await setup(page, { [kind]: true });
    const panel = monitor(page);
    await expect(panel).toContainText(
      kind === "setupRequired"
        ? "Dữ liệu theo dõi báo cáo tự động chưa sẵn sàng"
        : "Bạn không còn quyền xem theo dõi báo cáo tự động",
    );
    await expect(panel.getByRole("article")).toHaveCount(0);
    assertReadOnly(api.calls);
  });
}

for (const width of [320, 390]) {
  for (const dark of [false, true]) {
    test(`${width}px ${dark ? "dark" : "light"}: calendar, bounded cycle list and recipients fit the viewport`, async ({
      page,
    }) => {
      await page.setViewportSize({ width, height: 844 });
      const api = await setup(page);
      await page.evaluate(
        (value) => document.documentElement.classList.toggle("dark", value),
        dark,
      );
      const panel = monitor(page);
      const list = panel.getByRole("region", {
        name: "Danh sách kỳ báo cáo tự động",
        exact: true,
      });
      await expect(list.getByRole("article")).toHaveCount(5);
      expect(
        await list.evaluate((element) => ({
          max: getComputedStyle(element).maxHeight,
          scroll: element.scrollHeight > element.clientHeight,
        })),
      ).toEqual({ max: "640px", scroll: true });
      await panel
        .getByRole("button", { name: /^Từ ngày kết thúc kỳ:/ })
        .click();
      await expect(page.getByRole("dialog")).toBeVisible();
      expect(
        await page.evaluate(
          () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
      ).toBe(true);
      await page.keyboard.press("Escape");
      await list
        .getByRole("button", { name: "Xem người nhận", exact: true })
        .first()
        .click();
      const dialog = page.getByRole("dialog", {
        name: "Kết quả gửi theo người nhận",
      });
      await expect(dialog.getByRole("listitem")).toHaveCount(2);
      await dialog
        .getByRole("button", { name: "Mail tuần cá nhân", exact: true })
        .click();
      await expect(dialog.getByRole("listitem")).toHaveCount(20);
      const box = (await dialog.boundingBox())!;
      expect(box.y).toBeGreaterThanOrEqual(0);
      expect(box.y + box.height).toBeLessThanOrEqual(844);
      expect(
        await page.evaluate(
          () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
      ).toBe(true);
      await page.screenshot({
        path: `test-results/report-automation-${width}-${dark ? "dark" : "light"}.png`,
        fullPage: false,
      });
      await page.keyboard.press("Escape");
      assertReadOnly(api.calls);
    });
  }
}
