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
    balance: {
      checkpoint_id: 1,
      checkpoint_kind: "reconcile",
      checkpoint_microusd: 5000000,
      spent_since_microusd: 3800000,
      uncertain_microusd: 0,
      remaining_microusd: 1200000,
      reserved_microusd: 200000,
      available_microusd: 1000000,
      recorded_at: "2026-12-04T03:00:00Z",
      verified_at: "2026-12-04T03:00:00Z",
      verified_balance_microusd: 5000000,
      stale: false,
    },
    wallet_history: {
      entries: [
        {
          id: "charge:1",
          kind: "charge",
          delta_microusd: -3800000,
          balance_before_microusd: 5000000,
          balance_after_microusd: 1200000,
          occurred_at: "2026-12-04T03:30:00Z",
          actor_name: null,
          note: null,
          feature: "work_report_analysis",
          measured: true,
        },
      ],
      next_cursor: null,
    },
    checkpoints: [
      {
        id: 1,
        balance_microusd: 5000000,
        recorded_at: "2026-12-04T03:00:00Z",
        note: "Đối chiếu ban đầu",
      },
    ],
    alerts: [],
  };
}
async function setup(page: Page, prepare?: (data: AiCostAlertData) => void) {
  const data = alertData();
  prepare?.(data);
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
    } else if (path === root + "/wallet-history") {
      return route.fulfill({
        json: {
          data: {
            entries: [
              {
                id: "checkpoint:1",
                kind: "initial",
                delta_microusd: 5000000,
                balance_before_microusd: null,
                balance_after_microusd: 5000000,
                occurred_at: "2026-12-04T03:00:00Z",
                actor_name: "Admin",
                note: "Khởi tạo",
                feature: null,
                measured: null,
              },
            ],
            next_cursor: null,
          },
        },
      });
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
          if (
            body.expected_checkpoint_id !==
            (data.balance?.checkpoint_id ?? null)
          )
            return route.fulfill({
              status: 409,
              json: { message: "AI_BALANCE_CHECKPOINT_CHANGED" },
            });
          keys.add(body.request_key);
          const before = data.balance?.remaining_microusd ?? null;
          const amount = Number(body.amount_usd) * 1000000;
          const after = body.kind === "topup" ? before! + amount : amount;
          data.checkpoints.unshift({
            id: keys.size + 1,
            balance_microusd: after,
            recorded_at: "2026-12-04T04:00:00Z",
            note: body.note,
          });
          data.balance = {
            checkpoint_id: keys.size + 1,
            checkpoint_kind: body.kind,
            checkpoint_microusd: after,
            spent_since_microusd: 0,
            uncertain_microusd: 0,
            remaining_microusd: after,
            reserved_microusd: 200000,
            available_microusd: after - 200000,
            recorded_at: "2026-12-04T04:00:00Z",
            verified_at:
              body.kind === "topup"
                ? data.balance!.verified_at
                : "2026-12-04T04:00:00Z",
            verified_balance_microusd:
              body.kind === "topup"
                ? data.balance!.verified_balance_microusd
                : after,
            stale: false,
          };
          data.wallet_history.entries.unshift({
            id: "checkpoint:" + (keys.size + 1),
            kind: before === null ? "initial" : body.kind,
            delta_microusd: after - (before ?? 0),
            balance_before_microusd: before,
            balance_after_microusd: after,
            occurred_at: "2026-12-04T04:00:00Z",
            actor_name: "Admin",
            note: body.note,
            feature: null,
            measured: null,
          });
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
  const panel = page.getByRole("region", {
    name: "Thiết lập email cảnh báo AI",
  });
  await expect(panel.getByTestId("wallet-balance-card")).toBeVisible();
  return { data, writes, state, panel };
}

test("horizontal wallet adds top-ups, reconciles exact balance and keeps alert settings", async ({
  page,
}, testInfo) => {
  const { writes, panel } = await setup(page);
  const wallet = panel.getByRole("region", {
    name: "Ví số dư AI",
    exact: true,
  });
  await expect(wallet.getByTestId("balance-remaining")).toContainText(
    "1,20 USD",
  );
  await wallet
    .getByRole("button", { name: "Ghi nhận nạp thêm", exact: true })
    .click();
  await wallet.getByLabel("Số tiền nạp thêm (USD)").fill("10,00");
  await wallet.getByLabel("Ghi chú (tùy chọn)").fill("Nạp trên Billing");
  await wallet
    .getByRole("button", { name: "Ghi nhận nạp thêm", exact: true })
    .last()
    .click();
  await expect(wallet.getByTestId("balance-remaining")).toContainText(
    "11,20 USD",
  );
  await wallet
    .getByRole("button", { name: "Đối chiếu số dư Billing", exact: true })
    .click();
  await wallet.getByLabel("Số dư thực tế trên Billing (USD)").fill("10,95");
  await wallet
    .getByLabel("Lý do đối chiếu (bắt buộc)")
    .fill("Số dư thực tế sau đối chiếu");
  await wallet
    .getByRole("button", { name: "Xác nhận số dư thực tế", exact: true })
    .click();
  await expect(wallet.getByTestId("balance-remaining")).toContainText(
    "10,95 USD",
  );
  await expect(
    wallet.getByRole("region", { name: "Lịch sử biến động" }),
  ).toContainText("-0,25 USD");
  expect(writes.map((w) => w.path)).toEqual([
    root + "/wallet-transactions",
    root + "/wallet-transactions",
  ]);
  await panel.getByText("Mở thiết lập cảnh báo", { exact: true }).click();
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
  await page.screenshot({
    path: testInfo.outputPath("ai-wallet-horizontal-desktop.png"),
    fullPage: true,
  });
});

test("lost top-up response survives reload and recovers same receipt after later spend", async ({
  page,
}) => {
  const { data, state, writes, panel } = await setup(page);
  state.loseResponse = true;
  await panel
    .getByRole("button", { name: "Ghi nhận nạp thêm", exact: true })
    .click();
  await panel.getByLabel("Số tiền nạp thêm (USD)").fill("10");
  await panel
    .getByRole("button", { name: "Ghi nhận nạp thêm", exact: true })
    .last()
    .click();
  await expect(panel.getByRole("alert")).toContainText(
    "Chưa xác nhận được lần lưu",
  );
  data.balance!.remaining_microusd = 9700000;
  data.balance!.available_microusd = 9500000;
  data.balance!.spent_since_microusd = 1500000;
  await page.reload();
  await expect(page.getByLabel("Số tiền nạp thêm (USD)")).toBeDisabled();
  await page
    .getByRole("button", { name: "Khôi phục lần ghi nhận", exact: true })
    .click();
  await expect(page.getByTestId("balance-remaining")).toContainText("9,70 USD");
  expect(writes[0].body.request_key).toBe(writes[1].body.request_key);
  expect(data.checkpoints).toHaveLength(2);
});

test("stale reconciliation asks for reload instead of overwriting another manual movement", async ({
  page,
}) => {
  const { data, panel } = await setup(page);
  await panel
    .getByRole("button", { name: "Đối chiếu số dư Billing", exact: true })
    .click();
  await panel.getByLabel("Số dư thực tế trên Billing (USD)").fill("1");
  await panel.getByLabel("Lý do đối chiếu (bắt buộc)").fill("Billing");
  data.balance!.checkpoint_id = 99;
  data.balance!.remaining_microusd = 2200000;
  await panel
    .getByRole("button", { name: "Xác nhận số dư thực tế", exact: true })
    .click();
  await expect(panel.getByRole("alert")).toContainText("Mốc số dư đã thay đổi");
  await panel
    .getByRole("button", { name: "Cập nhật ví để đối chiếu", exact: true })
    .click();
  await expect(panel.getByTestId("balance-remaining")).toContainText(
    "2,20 USD",
  );
});

test("initial setup requires a Billing reason and then enables top-up", async ({
  page,
}) => {
  const { panel } = await setup(page, (data) => {
    data.balance = null;
    data.checkpoints = [];
    data.wallet_history.entries = [];
  });
  await expect(
    panel.getByRole("button", { name: "Ghi nhận nạp thêm", exact: true }),
  ).toBeDisabled();
  await panel
    .getByRole("button", { name: "Thiết lập số dư ban đầu", exact: true })
    .click();
  await panel.getByLabel("Số dư thực tế trên Billing (USD)").fill("5.00");
  await expect(panel.getByLabel("Lý do đối chiếu (bắt buộc)")).toHaveAttribute(
    "required",
    "",
  );
  await panel
    .getByLabel("Lý do đối chiếu (bắt buộc)")
    .fill("Khởi tạo từ Billing");
  await panel
    .getByRole("button", { name: "Xác nhận số dư thực tế", exact: true })
    .click();
  await expect(panel.getByTestId("balance-remaining")).toContainText(
    "5,00 USD",
  );
  await expect(
    panel.getByRole("button", { name: "Ghi nhận nạp thêm", exact: true }),
  ).toBeEnabled();
});

test("mobile dark wallet is neutral, fits viewport and missing migration preserves cost statistics", async ({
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
  const color = await panel
    .getByTestId("wallet-balance-card")
    .evaluate((el) => getComputedStyle(el).backgroundColor);
  expect(color).not.toBe("rgb(83, 57, 31)");
  await page.screenshot({
    path: testInfo.outputPath("ai-wallet-horizontal-mobile-dark.png"),
    fullPage: true,
  });
  data.schema_ready = false;
  await panel
    .getByRole("button", { name: "Tải lại thông tin ví", exact: true })
    .click();
  await expect(
    panel.getByText(/Cần chạy migration cảnh báo chi phí/),
  ).toBeVisible();
  await expect(page.getByTestId("cost-estimated")).toBeVisible();
  await expect(
    panel.getByRole("region", { name: "Ví số dư AI", exact: true }),
  ).toBeHidden();
});

test("wallet reads older history without invoking a model or writing data", async ({
  page,
}) => {
  const { panel, writes } = await setup(page, (data) => {
    data.wallet_history.next_cursor = "older-page";
  });
  await panel
    .getByRole("button", { name: "Xem biến động cũ hơn", exact: true })
    .click();
  await expect(
    panel.getByRole("region", { name: "Lịch sử biến động" }),
  ).toContainText("Thiết lập số dư ban đầu");
  await expect(
    panel.getByRole("button", { name: "Xem biến động cũ hơn", exact: true }),
  ).toBeHidden();
  expect(writes).toHaveLength(0);
});

for (const width of [1280, 390]) {
  test(`history stays bounded when loading and expanding entries at ${width}px`, async ({
    page,
  }, testInfo) => {
    await page.setViewportSize({ width, height: 900 });
    if (width === 390)
      await page.addInitScript(() => localStorage.setItem("theme", "dark"));
    const { panel, writes } = await setup(page, (data) => {
      const entry = data.wallet_history.entries[0];
      data.wallet_history.entries = Array.from({ length: 20 }, (_, index) => ({
        ...entry,
        id: `charge:${20 - index}`,
      }));
      data.wallet_history.next_cursor = "older-page";
    });
    const list = panel.getByRole("list", {
      name: "Lịch sử biến động",
      exact: true,
    });
    await expect(list.locator(":scope > li")).toHaveCount(20);
    const initial = await list.evaluate((el) => ({
      height: el.clientHeight,
      content: el.scrollHeight,
      pageHeight: document.documentElement.scrollHeight,
    }));
    expect(initial.height).toBeLessThanOrEqual(width >= 640 ? 480 : 384);
    expect(initial.content).toBeGreaterThan(initial.height);
    await list.locator("li summary").first().click();
    expect(await list.evaluate((el) => el.clientHeight)).toBe(initial.height);
    await list.focus();
    await page.keyboard.press("PageDown");
    await expect
      .poll(() => list.evaluate((el) => el.scrollTop))
      .toBeGreaterThan(0);
    await panel
      .getByRole("button", { name: "Xem biến động cũ hơn", exact: true })
      .click();
    await expect(list.locator(":scope > li")).toHaveCount(21);
    expect(await list.evaluate((el) => el.clientHeight)).toBe(initial.height);
    expect(
      await page.evaluate(() => document.documentElement.scrollHeight),
    ).toBeLessThanOrEqual(initial.pageHeight + 2);
    await list.scrollIntoViewIfNeeded();
    await page.screenshot({
      path: testInfo.outputPath(`wallet-history-scroll-${width}.png`),
      fullPage: false,
    });
    expect(writes).toHaveLength(0);
  });
}
