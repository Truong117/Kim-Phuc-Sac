import { expect, test, type Page } from "@playwright/test";

async function setup(page: Page, manager: boolean) {
  if (manager) await page.setViewportSize({ width: 1440, height: 1100 });
  await page.clock.setFixedTime(new Date("2026-12-01T04:00:00Z"));
  const requests: {
    path: string;
    method: string;
    start: string | null;
    end: string | null;
  }[] = [];
  await page.route("**/api/**", async (route) => {
    const request = route.request(),
      url = new URL(request.url());
    requests.push({
      path: url.pathname,
      method: request.method(),
      start: url.searchParams.get("start_date"),
      end: url.searchParams.get("end_date"),
    });
    if (request.method() === "POST") {
      await route.fulfill({
        status: 503,
        json: { message: "Dịch vụ AI thử nghiệm đang tạm dừng." },
      });
      return;
    }
    let json: unknown;
    if (url.pathname === "/api/auth/me")
      json = {
        id: 10001,
        name: "Nhân viên thử nghiệm",
        email: "staff@example.test",
        role: { name: manager ? "Admin" : "Office Staff" },
        organization: { id: 1, name: "KPS Test" },
        department: null,
        location: null,
      };
    else if (url.pathname === "/api/workspaces")
      json = { workspaces: [{ id: "internal", home: "/", sections: [] }] };
    else if (url.pathname === "/api/navigation")
      json = {
        items: manager
          ? ["ai.insights", "reports.history"]
          : ["reports.history"],
      };
    else if (url.pathname.endsWith("/periods")) json = { data: [] };
    else if (url.pathname === "/api/reports/my-summary")
      json = {
        data: {
          period: {
            start_date: url.searchParams.get("start_date"),
            end_date: url.searchParams.get("end_date"),
            days: 30,
            timezone: "Asia/Ho_Chi_Minh",
          },
          status: "not_analyzed",
          employee: null,
          source_reports: [],
          source_changed: false,
          updating: false,
          captured_at: null,
          is_mock: false,
        },
      };
    else if (url.pathname.endsWith("/preview"))
      json = {
        data: {
          enabled: true,
          mode: "fake",
          period: {
            start_date: url.searchParams.get("start_date"),
            end_date: url.searchParams.get("end_date"),
            days: Number(url.searchParams.get("days")),
            timezone: "Asia/Ho_Chi_Minh",
          },
          departments: [],
          max_days_back: 365,
          work_counts: {
            reports: 1,
            items: 1,
            completed: 1,
            in_progress: 0,
            blocked: 0,
          },
          employees: [],
          source_reports: [],
          run: null,
          latest_attempt: null,
          daily_coverage: null,
        },
      };
    else
      json = {
        data: [],
        unread_count: 0,
        meta: { total: 0, current_page: 1, last_page: 1 },
      };
    await route.fulfill({ json });
  });
  await page.goto(
    manager ? "/ai/insights?view=month" : "/reports/my-summary?view=month",
  );
  await expect(
    page.getByRole("heading", {
      name: manager ? "Phân tích AI" : "Tổng hợp báo cáo của tôi",
      exact: true,
    }),
  ).toBeVisible();
  if (manager)
    await expect(page.locator("main").locator("..")).toHaveCSS(
      "margin-inline-start",
      "290px",
    );
  return requests;
}

test("manager selects a brown A–B range in one popup without creating AI work", async ({
  page,
}, testInfo) => {
  const requests = await setup(page, true);
  const tabs = page.getByRole("navigation", { name: "Kỳ báo cáo" });
  for (const name of ["Ngày", "Tuần", "Tháng"])
    await expect(tabs.getByRole("button", { name, exact: true })).toBeVisible();
  const trigger = page.getByRole("button", { name: /Khoảng ngày báo cáo:/ });
  await expect(trigger).toContainText("01/11/2026 – 30/11/2026");
  await trigger.click();
  const dialog = page.getByRole("dialog", { name: "Khoảng ngày báo cáo" });
  await expect(dialog.locator("section")).toHaveCount(1);
  await expect(
    dialog.getByRole("combobox", { name: "Chọn tháng trên lịch" }),
  ).toHaveValue("10");
  const previous = dialog.getByRole("button", {
    name: "Tháng trước trên lịch",
    exact: true,
  });
  await expect(previous).toBeVisible();
  const arrowFill = await previous
    .locator("svg path")
    .evaluate((node) => getComputedStyle(node).fill);
  expect(arrowFill).not.toBe("none");
  const dialogBox = await dialog.boundingBox();
  expect(dialogBox!.width).toBeLessThanOrEqual(385);
  await dialog.locator('[data-range-date="2026-11-05"]').click();
  await expect(
    dialog.getByRole("button", { name: "Áp dụng", exact: true }),
  ).toBeDisabled();
  await dialog.locator('[data-range-date="2026-11-20"]').hover();
  await expect(
    dialog.locator('[data-range-date="2026-11-10"]'),
  ).toHaveAttribute("aria-pressed", "true");
  const background = await dialog
    .locator('[data-range-date="2026-11-10"]')
    .evaluate((e) => getComputedStyle(e.parentElement!).backgroundColor);
  expect(background).not.toBe("rgba(0, 0, 0, 0)");
  await dialog.locator('[data-range-date="2026-11-20"]').click();
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({
    path: testInfo.outputPath("manager-date-range.png"),
    fullPage: true,
    animations: "disabled",
  });
  await dialog.getByRole("button", { name: "Áp dụng", exact: true }).click();
  await expect(trigger).toContainText("05/11/2026 – 20/11/2026");
  await expect
    .poll(
      () => requests.filter((r) => r.path.endsWith("/preview")).at(-1)?.start,
    )
    .toBe("2026-11-05");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});

test("range popup normalizes reversed dates and rejects more than 31 days", async ({
  page,
}) => {
  const requests = await setup(page, true);
  await page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }).click();
  const dialog = page.getByRole("dialog", { name: "Khoảng ngày báo cáo" });
  await dialog.locator('[data-range-date="2026-11-25"]').click();
  await dialog.locator('[data-range-date="2026-11-10"]').click();
  await expect(dialog.getByRole("status")).toContainText("16 ngày");
  await dialog
    .getByRole("button", { name: "Tháng trước trên lịch", exact: true })
    .click();
  await dialog.locator('[data-range-date="2026-10-01"]').click();
  await dialog
    .getByRole("button", { name: "Tháng sau trên lịch", exact: true })
    .click();
  await dialog.locator('[data-range-date="2026-11-15"]').click();
  await expect(dialog.getByRole("alert")).toContainText("31 ngày");
  await expect(
    dialog.getByRole("button", { name: "Áp dụng", exact: true }),
  ).toBeDisabled();
  await dialog.getByRole("button", { name: "Hủy", exact: true }).click();
  await expect(
    page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }),
  ).toContainText("01/11/2026 – 30/11/2026");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});

test("personal tabs stay read-only with no AI navigation or company selectors on mobile", async ({
  page,
}, testInfo) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const requests = await setup(page, false);
  await expect(
    page.getByRole("link", { name: "Phân tích AI", exact: true }),
  ).toHaveCount(0);
  await expect(
    page.getByRole("button", { name: /Tạo.*phân tích/ }),
  ).toHaveCount(0);
  for (const name of ["Ngày", "Tuần", "Tháng"]) {
    await page
      .getByRole("navigation", { name: "Kỳ báo cáo" })
      .getByRole("button", { name, exact: true })
      .click();
    await expect(
      page.getByRole("heading", {
        name: "Tổng hợp báo cáo của tôi",
        exact: true,
      }),
    ).toBeVisible();
  }
  await page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }).click();
  const dialog = page.getByRole("dialog", { name: "Khoảng ngày báo cáo" });
  await expect(dialog).toBeVisible();
  const box = await dialog.boundingBox();
  expect(box!.x).toBeGreaterThanOrEqual(0);
  expect(box!.x + box!.width).toBeLessThanOrEqual(391);
  await page.screenshot({
    path: testInfo.outputPath("personal-mobile-date-range.png"),
    fullPage: true,
  });
  await dialog.locator('[data-range-date="2026-11-10"]').click();
  await dialog.locator('[data-range-date="2026-11-20"]').click();
  await dialog.getByRole("button", { name: "Áp dụng", exact: true }).click();
  await expect
    .poll(
      () =>
        requests.filter((r) => r.path === "/api/reports/my-summary").at(-1)
          ?.start,
    )
    .toBe("2026-11-10");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
  expect(requests.some((r) => r.path.startsWith("/api/ai/"))).toBe(false);
});

test("monthly generation requires explicit confirmation and cancellation stays read-only", async ({
  page,
}) => {
  const requests = await setup(page, true);
  const create = page.getByRole("button", {
    name: "Tạo / mở phân tích",
    exact: true,
  });
  await create.click();
  const dialog = page.getByRole("dialog", {
    name: "Xác nhận tổng hợp khoảng ngày",
  });
  await expect(dialog).toContainText("01/11/2026");
  await expect(dialog).toContainText("30/11/2026");
  await expect(dialog).toContainText("chi phí AI");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
  await dialog.getByRole("button", { name: "Hủy", exact: true }).click();
  await expect(dialog).toBeHidden();
  expect(requests.every((r) => r.method === "GET")).toBe(true);
  await create.click();
  await dialog
    .getByRole("button", { name: "Xác nhận tạo", exact: true })
    .click();
  await expect
    .poll(() => requests.filter((r) => r.method === "POST").length)
    .toBe(1);
});

for (const manager of [true, false]) {
  test(`${manager ? "manager" : "personal mobile"} browses older months and keeps a cross-month range without generating AI`, async ({
    page,
  }, testInfo) => {
    if (!manager) await page.setViewportSize({ width: 390, height: 844 });
    const requests = await setup(page, manager);
    await page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }).click();
    const dialog = page.getByRole("dialog", { name: "Khoảng ngày báo cáo" });
    const month = dialog.getByRole("combobox", {
      name: "Chọn tháng trên lịch",
    });
    const reads = () =>
      requests.filter(
        (r) =>
          r.path.endsWith("/preview") || r.path === "/api/reports/my-summary",
      );
    const before = reads().length;
    await month.selectOption("7");
    await expect(dialog.locator("section")).toHaveCount(1);
    await expect(
      dialog.locator('[data-range-date="2026-08-20"]'),
    ).toBeVisible();
    await dialog.locator('[data-range-date="2026-08-20"]').click();
    await dialog
      .getByRole("button", { name: "Tháng sau trên lịch", exact: true })
      .click();
    await expect(month).toHaveValue("8");
    await dialog.locator('[data-range-date="2026-09-10"]').hover();
    await expect(
      dialog.locator('[data-range-date="2026-09-01"]'),
    ).toHaveAttribute("aria-pressed", "true");
    await dialog.locator('[data-range-date="2026-09-10"]').click();
    await expect(dialog.getByRole("status")).toContainText("22 ngày");
    expect(reads()).toHaveLength(before);
    await page.screenshot({
      path: testInfo.outputPath(
        manager
          ? "single-calendar-manager.png"
          : "single-calendar-personal-mobile.png",
      ),
      fullPage: true,
      animations: "disabled",
    });
    await dialog.getByRole("button", { name: "Áp dụng", exact: true }).click();
    await expect.poll(() => reads().at(-1)?.start).toBe("2026-08-20");
    expect(reads().at(-1)?.end).toBe("2026-09-10");
    expect(requests.every((r) => r.method === "GET")).toBe(true);
  });
}

test("month and year navigation keeps the full permitted history and disables future dates", async ({
  page,
}) => {
  const requests = await setup(page, true);
  await page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }).click();
  const dialog = page.getByRole("dialog", { name: "Khoảng ngày báo cáo" });
  const month = dialog.getByRole("combobox", { name: "Chọn tháng trên lịch" });
  const year = dialog.getByRole("combobox", { name: "Chọn năm trên lịch" });
  await year.selectOption("2025");
  await expect(month).toHaveValue("11");
  await expect(dialog.locator('[data-range-date="2025-12-01"]')).toBeEnabled();
  await expect(
    dialog.getByRole("button", { name: "Tháng trước trên lịch", exact: true }),
  ).toBeDisabled();
  await expect(
    year.getByRole("option", { name: "2024", exact: true }),
  ).toHaveCount(0);
  await expect(dialog).toContainText("01/12/2025");
  await expect(dialog).toContainText("01/12/2026");
  await year.selectOption("2026");
  await expect(
    dialog.getByRole("button", { name: "Tháng sau trên lịch", exact: true }),
  ).toBeDisabled();
  await expect(dialog.locator('[data-range-date="2026-12-02"]')).toBeDisabled();
  await dialog
    .getByRole("button", { name: "Tháng trước trên lịch", exact: true })
    .click();
  await expect(month).toHaveValue("10");
  await dialog.locator('[data-range-date="2026-11-01"]').focus();
  await expect(
    dialog.locator('[data-range-date="2026-11-01"]'),
  ).toHaveAttribute("tabindex", "0");
  await dialog.getByRole("button", { name: "Hủy", exact: true }).click();
  await expect(
    page.getByRole("button", { name: /Khoảng ngày báo cáo:/ }),
  ).toContainText("01/11/2026 – 30/11/2026");
  expect(requests.every((r) => r.method === "GET")).toBe(true);
});
