import { expect, test, type Page } from "@playwright/test";
import type { MailHistoryEntry } from "../src/services/mailService";

const endpoint = "/api/integrations/mail/reminder-tests";
const subject = "[KPS] [GỬI THỬ] Nhắc báo cáo ngày 07/12/2026 trước 23:00";
async function setup(
  page: Page,
  options: {
    uncertain?: boolean;
    unknown?: boolean;
    denied?: boolean;
    queued?: boolean;
    validation?: boolean;
  } = {},
) {
  const sends: Record<string, unknown>[] = [];
  const processes: string[] = [];
  const reads: string[] = [];
  let entry: MailHistoryEntry | null = null;
  let pendingKey = "";
  await page.route("**/api/**", async (route) => {
    const request = route.request(),
      path = new URL(request.url()).pathname;
    if (path === "/api/auth/me")
      return route.fulfill({
        json: {
          id: 1,
          name: "Người gửi",
          email: "sender@gmail.com",
          organization: { id: 1, name: "KPS" },
          role: { name: "Admin" },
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
        json: { can_view: !options.denied, can_configure: !options.denied },
      });
    if (path === "/api/integrations/mail/recipients")
      return route.fulfill({
        json: {
          data: [
            {
              id: "1",
              name: "Người gửi",
              email: "sender@gmail.com",
              department: null,
              test_allowed: false,
              send_allowed: true,
              reminder_test_allowed: true,
            },
            {
              id: "2",
              name: "Nguyễn Văn An",
              email: "an@gmail.com",
              department: null,
              test_allowed: false,
              send_allowed: true,
              reminder_test_allowed: true,
            },
            {
              id: "3",
              name: "Email tạm",
              email: "temp@kps.local",
              department: null,
              test_allowed: false,
              send_allowed: true,
              reminder_test_allowed: false,
            },
          ],
        },
      });
    if (path === "/api/integrations/mail")
      return route.fulfill({
        json: {
          data: {
            enabled: true,
            configured: true,
            schema_ready: true,
            send_enabled: true,
            status: "connected",
            email: "sender@gmail.com",
            from_name: "KPS",
            history: entry ? [entry] : [],
          },
          actions: { can_configure: true },
        },
      });
    if (path === endpoint + "/preview") {
      reads.push(path);
      return route.fulfill({
        json: {
          data: {
            subject,
            body: "GỬI THỬ — Không xác nhận người nhận thiếu báo cáo.\n\nMở báo cáo hôm nay: https://kps.example.test/reports/new",
            fingerprint: "a".repeat(64),
          },
        },
      });
    }
    if (path === endpoint && request.method() === "POST") {
      const payload = request.postDataJSON();
      sends.push(payload);
      expect(Object.keys(payload).sort()).toEqual([
        "preview_fingerprint",
        "recipient_user_id",
        "request_key",
      ]);
      if (options.validation)
        return route.fulfill({
          status: 422,
          json: { errors: { recipient_user_id: ["Inactive"] } },
        });
      pendingKey = payload.request_key;
      entry = {
        id: "test-mail",
        recipient_user_id: String(payload.recipient_user_id),
        recipient_email:
          payload.recipient_user_id === 1 ? "sender@gmail.com" : "an@gmail.com",
        subject,
        created_by: "1",
        kind: "report_reminder_test",
        status: options.unknown
          ? "unknown"
          : options.queued
            ? "queued"
            : "accepted",
        error_code: null,
        created_at: "2026-12-07T02:00:00Z",
        accepted_at: null,
      };
      if (options.uncertain) return route.abort("failed");
      return route.fulfill({ status: 202, json: { data: entry } });
    }
    if (path.startsWith(endpoint + "/") && request.method() === "GET") {
      reads.push(path);
      return entry && path.endsWith(pendingKey)
        ? route.fulfill({ json: { data: entry } })
        : route.fulfill({ status: 404, json: { message: "Not found" } });
    }
    if (path.endsWith("/process") && path.startsWith(endpoint)) {
      processes.push(path);
      if (entry) entry.status = "accepted";
      return route.fulfill({ status: 202, json: { data: entry } });
    }
    if (path.startsWith("/api/ai/"))
      throw new Error("Reminder tests must not call AI");
    if (request.method() !== "GET")
      throw new Error("Unexpected write: " + path);
    return route.fulfill({
      json: {
        data: [],
        unread_count: 0,
        meta: { total: 0, current_page: 1, last_page: 1 },
      },
    });
  });
  await page.goto("/integrations");
  if (!options.denied)
    await page.getByRole("tab", { name: "Mail", exact: true }).click();
  return { sends, processes, reads };
}
async function open(page: Page) {
  await page
    .getByRole("button", { name: "Gửi thử mail nhắc báo cáo", exact: true })
    .click();
  const dialog = page.getByRole("dialog");
  await expect(dialog.getByText(subject, { exact: true })).toBeVisible();
  return dialog;
}

test("preview is read-only, allows exactly one real account and sends the server template only after an explicit click", async ({
  page,
}) => {
  const api = await setup(page);
  const dialog = await open(page);
  expect(api.sends).toHaveLength(0);
  await expect(dialog.getByRole("combobox")).not.toHaveAttribute("multiple");
  await expect(dialog.getByRole("option", { name: /Email tạm/ })).toHaveCount(
    0,
  );
  await dialog.getByLabel("Người nhận duy nhất").selectOption("2");
  await dialog
    .getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    })
    .click();
  await expect(dialog.getByText(/Gmail đã nhận thư thử/)).toBeVisible();
  expect(api.sends).toHaveLength(1);
  expect(api.sends[0].recipient_user_id).toBe(2);
  await dialog
    .getByRole("button", { name: "Tải lại / kiểm tra kết quả", exact: true })
    .click();
  await expect(dialog.getByText(/Gmail đã nhận thư thử/)).toBeVisible();
  expect(api.sends).toHaveLength(1);
  expect(api.processes).toHaveLength(0);
});

test("lost response survives reload and reads the same result without resending", async ({
  page,
}) => {
  const api = await setup(page, { uncertain: true });
  let dialog = await open(page);
  await dialog.getByLabel("Người nhận duy nhất").selectOption("1");
  await dialog
    .getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    })
    .click();
  await expect(dialog.getByRole("alert")).toContainText("Chưa xác nhận");
  await expect(
    dialog.getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    }),
  ).toBeDisabled();
  const key = String(api.sends[0].request_key);
  await page.reload();
  await page.getByRole("tab", { name: "Mail", exact: true }).click();
  dialog = await open(page);
  await expect(dialog.getByText(/Gmail đã nhận thư thử/)).toBeVisible();
  await expect(dialog.getByLabel("Người nhận duy nhất")).toBeDisabled();
  expect(api.reads).toContain(endpoint + "/" + key);
  expect(api.sends).toHaveLength(1);
});

test("unknown outcomes cannot create another test or retry automatically", async ({
  page,
}) => {
  const api = await setup(page, { unknown: true });
  const dialog = await open(page);
  await dialog.getByLabel("Người nhận duy nhất").selectOption("2");
  await dialog
    .getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    })
    .click();
  await expect(
    dialog.getByText("Chưa xác định kết quả", { exact: true }),
  ).toBeVisible();
  await expect(
    dialog.getByRole("button", { name: "Tạo lượt thử mới", exact: true }),
  ).toHaveCount(0);
  await dialog
    .getByRole("button", { name: "Tải lại / kiểm tra kết quả", exact: true })
    .click();
  await expect(dialog.getByLabel("Người nhận duy nhất")).toBeDisabled();
  expect(api.sends).toHaveLength(1);
  expect(api.processes).toHaveLength(0);
});

test("queued mail retries only its existing message when explicitly requested", async ({
  page,
}) => {
  const api = await setup(page, { queued: true });
  const dialog = await open(page);
  await dialog.getByLabel("Người nhận duy nhất").selectOption("2");
  await dialog
    .getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    })
    .click();
  await dialog
    .getByRole("button", { name: "Thử lại thư đang chờ", exact: true })
    .click();
  await expect(dialog.getByText(/Gmail đã nhận thư thử/)).toBeVisible();
  expect(api.sends).toHaveLength(1);
  expect(api.processes).toEqual([endpoint + "/test-mail/process"]);
});

test("storage failure blocks sending before the first API write", async ({
  page,
}) => {
  const api = await setup(page);
  const dialog = await open(page);
  await dialog.getByLabel("Người nhận duy nhất").selectOption("2");
  await page.evaluate(() => {
    Storage.prototype.setItem = () => {
      throw new Error("Blocked");
    };
  });
  await dialog
    .getByRole("button", {
      name: "Gửi thử ngay cho người đã chọn",
      exact: true,
    })
    .click();
  await expect(dialog.getByRole("alert")).toContainText("Không lưu được");
  expect(api.sends).toHaveLength(0);
});

for (const dark of [false, true]) {
  test(`320px ${dark ? "dark" : "light"}: single-recipient test preview fits and closes by keyboard`, async ({
    page,
  }) => {
    await page.setViewportSize({ width: 320, height: 740 });
    await setup(page);
    if (dark)
      await page.evaluate(() => document.documentElement.classList.add("dark"));
    const dialog = await open(page);
    await dialog.getByLabel("Người nhận duy nhất").selectOption("1");
    await expect(dialog).toBeVisible();
    expect(
      await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth,
      ),
    ).toBe(true);
    await page.keyboard.press("Escape");
    await expect(dialog).toHaveCount(0);
  });
}

test("people without Mail access cannot see the test button or load its preview", async ({
  page,
}) => {
  const api = await setup(page, { denied: true });
  await expect(
    page.getByRole("button", {
      name: "Gửi thử mail nhắc báo cáo",
      exact: true,
    }),
  ).toHaveCount(0);
  expect(api.reads).toHaveLength(0);
});
