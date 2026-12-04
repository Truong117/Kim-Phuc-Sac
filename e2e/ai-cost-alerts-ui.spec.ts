import { expect, test, type Page } from "@playwright/test";
import type { AiCostAlertData } from "../src/services/aiCostAlertService";

const root = "/api/ai/cost-alerts";
function alertData(): AiCostAlertData {
  return {
    schema_ready: true,
    scheduler_mode: "embedded",
    settings: {
      enabled: false,
      spike_min_usd: "1.000000",
      spike_multiplier: 3,
      low_balance_usd: "5.000000",
      critical_balance_usd: "2.000000",
    },
    last_checked_at: null,
    last_error: null,
    recipients: [
      { id: 1, name: "Admin KPS", email: "admin@example.org" },
      { id: 2, name: "Trợ lý KPS", email: "assistant@example.org" },
    ],
    balance: null,
    checkpoints: [],
    alerts: [],
  };
}
async function setup(page: Page) {
  const data = alertData();
  const writes: { path: string; body: Record<string, unknown> }[] = [];
  const keys = new Set<string>();
  const state = { loseResponse: false, status: 200 };
  await page.route("**/api/**", async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const path = url.pathname;
    let json: unknown = { data: [] };
    if (path === "/api/auth/me")
      json = {
        id: 1,
        name: "Admin",
        email: "admin@example.org",
        role: { name: "Admin" },
        organization: { id: 1, name: "KPS" },
        department: null,
        location: null,
      };
    else if (path === "/api/navigation") json = { items: ["ai.costs"] };
    else if (path === "/api/workspaces")
      json = { workspaces: [{ id: "internal", home: "/", sections: [] }] };
    else if (path === "/api/ai/costs") {
      const metrics = {
        records: 0,
        attempts: 0,
        input_tokens: 0,
        output_tokens: 0,
        estimated_cost_microusd: 0,
        reserved_cost_microusd: 0,
        completed: 0,
        failed: 0,
        rejected: 0,
        running: 0,
        missing_usage: 0,
        retried_records: 0,
      };
      json = {
        data: {
          period: {
            start_date: "2026-12-01",
            end_date: "2026-12-04",
            timezone: "Asia/Ho_Chi_Minh",
          },
          environment: "production",
          currency: "USD",
          fetched_at: "2026-12-04T03:00:00Z",
          summary: metrics,
          daily: [],
          features: [],
          models: [],
          options: { features: [], models: [] },
          records: [],
          pagination: { page: 1, last_page: 1, total: 0, per_page: 20 },
        },
      };
    } else if (path.startsWith(root)) {
      if (state.status !== 200)
        return route.fulfill({
          status: state.status,
          json: { message: "Denied" },
        });
      if (req.method() !== "GET") {
        const body = req.postDataJSON();
        writes.push({ path, body });
        if (req.method() === "PATCH") data.settings = body;
        else if (!keys.has(body.request_key)) {
          keys.add(body.request_key);
          data.checkpoints.unshift({
            id: keys.size,
            balance_microusd: Number(body.balance_usd) * 1000000,
            recorded_at: "2026-12-04T03:00:00Z",
            note: body.note,
          });
          data.balance = {
            checkpoint_id: keys.size,
            checkpoint_microusd: Number(body.balance_usd) * 1000000,
            spent_since_microusd: 0,
            uncertain_microusd: 0,
            remaining_microusd: Number(body.balance_usd) * 1000000,
            reserved_microusd: 0,
            available_microusd: Number(body.balance_usd) * 1000000,
            recorded_at: "2026-12-04T03:00:00Z",
            stale: false,
          };
        }
        if (state.loseResponse) {
          state.loseResponse = false;
          return route.abort("failed");
        }
      }
      return route.fulfill({
        status: req.method() === "POST" ? 201 : 200,
        json: { data },
      });
    } else if (path.includes("/ai/"))
      throw new Error("Unexpected paid AI request: " + path);
    else if (path.includes("notifications"))
      json = { data: [], unread_count: 0, meta: { unread_count: 0 } };
    await route.fulfill({ json });
  });
  await page.goto("/ai/costs");
  await page
    .getByRole("button", { name: "Mở thiết lập cảnh báo", exact: true })
    .click();
  const panel = page.getByRole("region", {
    name: "Thiết lập email cảnh báo AI",
  });
  await expect(
    panel.getByLabel("Bật email cảnh báo chi phí và số dư ước tính"),
  ).toBeVisible();
  return { data, writes, state, panel };
}

test("configure warning mail and absolute Billing checkpoint while keeping model calls absent", async ({
  page,
}, testInfo) => {
  const { writes, panel } = await setup(page);
  await expect(panel.getByText(/Admin KPS.*Trợ lý KPS/)).toBeVisible();
  await expect(
    panel.getByText("Số dư ước tính từ mốc Billing nhập thủ công", {
      exact: true,
    }),
  ).toBeVisible();
  await panel
    .getByLabel("Bật email cảnh báo chi phí và số dư ước tính")
    .check();
  await panel
    .getByRole("button", { name: "Lưu thiết lập cảnh báo", exact: true })
    .click();
  await expect(
    panel.getByText(
      "Đã lưu thiết lập. Bộ kiểm tra tự động sẽ áp dụng ở lượt kế tiếp.",
      { exact: true },
    ),
  ).toBeVisible();
  await panel.getByLabel("Số dư hiện trên Billing (USD)").fill("20.50");
  await panel.getByLabel("Ghi chú đối chiếu (tùy chọn)").fill("Số dư sau nạp");
  await panel
    .getByRole("button", { name: "Lưu mốc số dư Billing", exact: true })
    .click();
  await expect(panel.getByTestId("balance-remaining")).toContainText(
    "20,5000",
  );
  expect(writes.map((w) => w.path)).toEqual([root, root + "/checkpoints"]);
  await page.screenshot({
    path: testInfo.outputPath("ai-cost-alerts-desktop.png"),
    fullPage: true,
  });
});

test("lost checkpoint response survives reload and retries the same receipt without resetting later spend", async ({
  page,
}) => {
  const { state, data, writes, panel } = await setup(page);
  state.loseResponse = true;
  await panel.getByLabel("Số dư hiện trên Billing (USD)").fill("20");
  await panel
    .getByRole("button", { name: "Lưu mốc số dư Billing", exact: true })
    .click();
  await expect(panel.getByRole("alert")).toContainText(
    "Chưa xác nhận được lần lưu",
  );
  data.balance!.remaining_microusd = 18500000;
  data.balance!.available_microusd = 18500000;
  data.balance!.spent_since_microusd = 1500000;
  await page.reload();
  await page
    .getByRole("button", { name: "Mở thiết lập cảnh báo", exact: true })
    .click();
  const restored = page.getByRole("region", {
    name: "Thiết lập email cảnh báo AI",
  });
  await expect(
    restored.getByLabel("Số dư hiện trên Billing (USD)"),
  ).toBeDisabled();
  await restored
    .getByRole("button", { name: "Khôi phục lần lưu số dư", exact: true })
    .click();
  await expect(restored.getByTestId("balance-remaining")).toContainText(
    "18,5000",
  );
  expect(writes[0].body.request_key).toBe(writes[1].body.request_key);
  expect(data.checkpoints).toHaveLength(1);
});

test("mobile dark settings stay within viewport and missing migration does not remove recorded costs", async ({
  page,
}, testInfo) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => localStorage.setItem("theme", "dark"));
  const { data, panel } = await setup(page);
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth,
    ),
  ).toBe(true);
  await page.screenshot({
    path: testInfo.outputPath("ai-cost-alerts-mobile-dark.png"),
    fullPage: true,
  });
  data.schema_ready = false;
  await panel
    .getByRole("button", { name: "Cập nhật thông tin cảnh báo", exact: true })
    .click();
  await expect(
    panel.getByText(/Cần chạy migration cảnh báo chi phí/),
  ).toBeVisible();
  await expect(page.getByTestId("cost-estimated")).toBeVisible();
  await expect(
    panel.getByRole("button", { name: "Lưu thiết lập cảnh báo", exact: true }),
  ).toBeHidden();
});
