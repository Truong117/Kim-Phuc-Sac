import { expect, test, type Page } from "@playwright/test";
import type { MailHistoryEntry } from "../src/services/mailService";

const baseAudit: NonNullable<MailHistoryEntry["audit"]> = {
  source: "automatic",
  source_detail: "company_report",
  created_by_name: "Quang Trường",
  recipient_name: "Người nhận",
  period: { kind: "weekly", start_date: "2026-11-15", end_date: "2026-11-21" },
  scheduled_at: "2026-11-22T01:00:00Z",
  expires_at: "2026-11-28T17:00:00Z",
  started_at: "2026-12-07T10:23:00Z",
  updated_at: "2026-12-07T10:24:00Z",
  attempts: 1,
};
const entries: MailHistoryEntry[] = Array.from({ length: 12 }, (_, index) => ({
  id: `history-${index}`,
  created_by: index === 1 ? "1" : "9",
  recipient_user_id: "2",
  recipient_email: "recipient@example.test",
  subject: `Thư lịch sử ${index + 1}`,
  kind: "internal",
  status: index === 2 ? "cancelled" : "accepted",
  error_code: index === 2 ? "REPORT_AUTOMATION_MAIL_EXPIRED" : null,
  created_at: "2026-12-07T10:23:00Z",
  accepted_at: index === 2 ? null : "2026-12-07T10:24:00Z",
  audit:
    index === 1
      ? {
          ...baseAudit,
          source: "manual",
          source_detail: "compose",
          created_by_name: "Trợ lý",
          period: null,
          scheduled_at: null,
          expires_at: null,
        }
      : index === 3
        ? {
            ...baseAudit,
            source: "unknown",
            source_detail: "unknown",
            created_by_name: null,
            period: null,
            scheduled_at: null,
            expires_at: null,
          }
        : index === 4
          ? undefined
          : baseAudit,
}));

async function setup(
  page: Page,
  history: MailHistoryEntry[] = structuredClone(entries),
) {
  const calls: { method: string; path: string }[] = [];
  let current = history;
  await page.route("**/api/**", async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    calls.push({ method: request.method(), path });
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
      return route.fulfill({ json: { can_view: true, can_configure: false } });
    if (path === "/api/integrations/mail")
      return route.fulfill({
        json: {
          data: {
            enabled: true,
            configured: true,
            schema_ready: true,
            send_enabled: true,
            expected_email: "kimphucsac@gmail.com",
            status: "connected",
            email: "kimphucsac@gmail.com",
            connected_at: null,
            from_name: "Kim Phục Sắc - Nội bộ",
            history: current,
          },
          actions: { can_configure: false },
        },
      });
    if (path === "/api/integrations/mail/recipients")
      return route.fulfill({
        json: {
          data: [
            {
              id: "2",
              name: "Người nhận",
              email: "recipient@example.test",
              department: null,
              test_allowed: false,
              send_allowed: true,
            },
          ],
        },
      });
    if (path === "/api/integrations/references")
      return route.fulfill({ json: { data: [] } });
    if (path === "/api/integrations")
      return route.fulfill({
        json: { data: [], actions: { can_manage: false } },
      });
    if (path === "/api/integrations/mail/messages/history-1/content")
      return route.fulfill({
        json: {
          data: { subject: "Nội dung dùng lại", body: "Bản nháp kiểm tra" },
        },
      });
    if (
      path.startsWith("/api/integrations/mail/") ||
      path.startsWith("/api/ai/")
    )
      throw new Error(`Unexpected request: ${request.method()} ${path}`);
    return route.fulfill({
      json: {
        data: [],
        unread_count: 0,
        meta: { total: 0, current_page: 1, last_page: 1 },
      },
    });
  });
  await page.goto("/integrations");
  await page.getByRole("tab", { name: "Mail", exact: true }).click();
  return {
    calls,
    setHistory: (value: MailHistoryEntry[]) => {
      current = value;
    },
  };
}

test("history attributes automatic vs manual sends, shows period, times and cancellation reason, preserves private reuse", async ({
  page,
}) => {
  const api = await setup(page);
  const history = page.getByRole("region", {
    name: "Danh sách lịch sử gửi mail",
  });
  const rows = history.getByRole("listitem");
  await expect(rows).toHaveCount(5);
  await expect(rows.nth(0)).toContainText("Tài khoản chạy tự động");
  await expect(rows.nth(0)).toContainText("Quang Trường");
  expect(
    await rows
      .nth(0)
      .getByText("Tự động", { exact: true })
      .evaluate((element) => getComputedStyle(element).color),
  ).toBe("rgb(139, 99, 58)");
  await expect(rows.nth(0)).toContainText("Tuần · 15/11/26 – 21/11/26");
  await expect(rows.nth(0)).toContainText("08:00 22/11/26");
  await expect(rows.nth(0)).toContainText("17:24 7/12/26");
  await expect(rows.nth(1)).toContainText("Người tạo lệnh");
  await expect(rows.nth(1)).toContainText("Trợ lý");
  await expect(rows.nth(1)).toContainText("Không có kỳ báo cáo liên kết");
  await expect(rows.nth(2)).toContainText("Đã hủy");
  await expect(rows.nth(2)).toContainText(
    "Đã bỏ qua vì đã hết ngày hoặc tuần được phép gửi báo cáo tự động.",
  );
  await expect(rows.nth(3)).toContainText("Chưa rõ nguồn lệnh");
  await expect(rows.nth(3)).toContainText("Tài khoản #9");
  await expect(rows.nth(4)).toContainText("Thư lịch sử 5"); // Legacy batch result without audit remains readable.
  await expect(
    history.getByRole("button", { name: "Dùng lại nội dung" }),
  ).toHaveCount(1);
  await rows.nth(0).getByText("Chi tiết xử lý", { exact: true }).click();
  await expect(rows.nth(0)).toContainText("Mã thư: history-0");
  await expect(rows.nth(0)).toContainText("Số lần xử lý: 1");
  await rows
    .nth(0)
    .getByRole("button", { name: "Thông tin trạng thái gửi" })
    .focus();
  await expect(rows.nth(0).getByRole("tooltip")).toBeVisible();
  await page.keyboard.press("Escape");
  expect(
    api.calls.filter(
      (call) => call.method !== "GET" || call.path.startsWith("/api/ai/"),
    ),
  ).toEqual([]);
  await history.evaluate((element) => {
    element.scrollTop = 0;
  });
  await history.scrollIntoViewIfNeeded();
  await page.screenshot({
    path: "test-results/mail-history-desktop.png",
    fullPage: false,
  });
});

test("pagination remains bounded, does not fetch or send, and clamps after a refresh", async ({
  page,
}) => {
  const api = await setup(page);
  const history = page.getByRole("region", {
    name: "Danh sách lịch sử gửi mail",
  });
  const nav = page.getByRole("navigation", {
    name: "Phân trang lịch sử gửi mail",
  });
  await expect(
    nav.getByRole("button", { name: "Trước", exact: true }),
  ).toBeDisabled();
  const count = api.calls.length;
  await nav.getByRole("button", { name: "Tiếp", exact: true }).click();
  await expect(history.getByRole("listitem")).toHaveCount(5);
  await expect(history).toContainText("Thư lịch sử 6");
  await nav.getByRole("button", { name: "Tiếp", exact: true }).click();
  await expect(history.getByRole("listitem")).toHaveCount(2);
  await expect(
    page.getByText("Hiển thị 11–12 / 12 yêu cầu", { exact: true }),
  ).toBeVisible();
  await expect(
    nav.getByRole("button", { name: "Tiếp", exact: true }),
  ).toBeDisabled();
  expect(api.calls.length).toBe(count);
  api.setHistory([entries[0]]);
  await page
    .getByRole("button", { name: "Tải lại trạng thái", exact: true })
    .click();
  await expect(history.getByRole("listitem")).toHaveCount(1);
  await expect(nav).toHaveCount(0);
  await expect(
    page.getByText("Hiển thị 1–1 / 1 yêu cầu", { exact: true }),
  ).toBeVisible();
  expect(
    api.calls.filter(
      (call) => call.method !== "GET" || call.path.startsWith("/api/ai/"),
    ),
  ).toEqual([]);
});

test.describe("mobile history and sent explanation", () => {
  test.use({ hasTouch: true });
  for (const width of [320, 390]) {
    for (const dark of [false, true]) {
      test(`${width}px ${dark ? "dark" : "light"}: history scrolls inside its box and the explanation remains fully visible`, async ({
        page,
      }) => {
        await page.setViewportSize({ width, height: 844 });
        await setup(page);
        await page.evaluate(
          (enabled) =>
            document.documentElement.classList.toggle("dark", enabled),
          dark,
        );
        const history = page.getByRole("region", {
          name: "Danh sách lịch sử gửi mail",
        });
        await history.scrollIntoViewIfNeeded();
        await expect(history).toBeVisible();
        const bounds = await history.evaluate((element) => ({
          height: element.clientHeight,
          overflow: getComputedStyle(element).overflowY,
          scroll: element.scrollHeight,
          width: element.clientWidth,
          scrollWidth: element.scrollWidth,
        }));
        expect(bounds).toMatchObject({ height: 512, overflow: "auto" });
        expect(bounds.scroll).toBeGreaterThan(bounds.height);
        await history
          .getByRole("button", { name: "Thông tin trạng thái gửi" })
          .first()
          .tap();
        const tooltip = history.getByRole("tooltip");
        await expect(tooltip).toBeVisible();
        const box = (await history.boundingBox())!;
        const tooltipBox = (await tooltip.boundingBox())!;
        expect(tooltipBox.x).toBeGreaterThanOrEqual(box.x);
        expect(tooltipBox.x + tooltipBox.width).toBeLessThanOrEqual(
          box.x + box.width,
        );
        expect(
          await history.evaluate(
            (element) => element.scrollWidth <= element.clientWidth,
          ),
        ).toBe(true);
        expect(
          await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
          ),
        ).toBe(true);
        await page.screenshot({
          path: `test-results/mail-history-mobile-${width}-${dark ? "dark" : "light"}.png`,
          fullPage: false,
        });
      });
    }
  }
});
