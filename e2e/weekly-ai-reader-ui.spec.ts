import { expect, test, type Page } from "@playwright/test";
import type {
  AnalysisEmployee,
  AnalysisResult,
  WorkReportAnalysis,
} from "../src/types/workReportAnalysis";

const root = "/api/ai/work-report-analyses";
const evidence = [{ report_id: 71, item_id: 711, quote: "Đã thiết kế 2 ảnh" }];
function result(legacy = false): AnalysisResult {
  return {
    overview: [
      {
        text: "Nhận xét có căn cứ: Đã có sản phẩm; chưa có số liệu hiệu quả quảng cáo.",
        evidence,
      },
    ],
    highlights: [],
    ongoing: [],
    attention: [],
    support: [],
    uncertainties: [],
    recommendations: [
      {
        text: "Đề xuất: Đối chiếu kết quả chiến dịch",
        evidence,
        ...(legacy
          ? {}
          : {
              priority: "high" as const,
              rationale: "Nguồn ghi nhận sản phẩm",
              impact: "Chưa đủ dữ kiện về chuyển đổi",
              action: "Đối chiếu chi phí và đơn hàng cùng kỳ",
              expected_outcome: "Có căn cứ quyết định ngân sách",
              verification: "Kiểm tra thống kê chiến dịch và đơn hàng",
              decision_needed: "Chọn kỳ đối chiếu",
            }),
      },
    ],
  };
}
function employee(id: number, name: string): AnalysisEmployee {
  return {
    employee_id: id,
    name,
    department_name: "Nội dung",
    status: "completed",
    completed_units: 1,
    total_units: 1,
    failed_units: 0,
    source_report_ids: [71],
    result: result(),
    work_groups: [
      { title: `Thiết kế của ${name}`, text: "Đã thiết kế 2 ảnh", evidence },
      {
        title: `Đăng bài của ${name}`,
        text: "Đã đăng 1 bài",
        evidence: [{ report_id: 71, item_id: 712, quote: "Đăng bài" }],
      },
    ],
    work_inventory: [
      {
        content: "Chi tiết gốc",
        observations: [
          {
            report_id: 71,
            item_id: 711,
            date: "2026-11-01",
            status: "COMPLETED",
            result: "Đã thiết kế 2 ảnh",
            note: null,
          },
        ],
      },
    ],
    work_totals: [
      {
        metric: "Ảnh đã tạo",
        total: 2,
        unit: "ảnh",
        status: "confirmed",
        entries: [],
      },
      {
        metric: "Doanh thu",
        total: null,
        unit: "đồng",
        status: "needs_confirmation",
        entries: [],
      },
    ],
  };
}
function sampleRun(
  options: {
    partial?: boolean;
    truncated?: boolean;
    changed?: boolean;
    legacy?: boolean;
    readable?: boolean;
    figures?: boolean;
    days?: 1 | 7 | 30;
    quantityReview?: boolean;
    unknown?: boolean;
    regeneration?: boolean;
    recovery?: boolean;
  } = {},
): WorkReportAnalysis {
  const employees = [employee(7, "Nhân viên A"), employee(8, "Nhân viên B")];
  if (options.quantityReview) {
    employees[0].work_totals!.push({
      metric: "Video đã dựng",
      unit: "video",
      total: null,
      status: "needs_confirmation",
      entries: [
        {
          report_id: 71,
          item_id: 711,
          quote: "Đã thiết kế 2 ảnh",
          quantity: 2,
          basis: "unclear",
        },
      ],
    });
  }
  if ((options.days ?? 7) === 7) {
    employees[0].weekly_revenue = {
      amount: 2000000,
      display: "2.000.000 đồng",
    };
    employees[1].weekly_revenue = {
      amount: 1500000,
      display: "1.500.000 đồng",
    };
  }
  if (options.figures) {
    employees[0].weekly_figures = [
      {
        label: "Ảnh và video/Reel đã đăng",
        text: "6 ảnh, 4 video/Reel (2 kênh)",
      },
    ];
    employees[1].weekly_figures = [
      {
        label: "Ảnh và video/Reel đã đăng",
        text: "2 ảnh, 1 video/Reel (1 kênh)",
      },
    ];
  }
  if (options.partial || options.truncated)
    employees[1] = {
      ...employees[1],
      status: "failed",
      result: null,
      work_groups: [],
      work_totals: [],
      completed_units: 0,
      failed_units: 1,
    };
  return {
    id: 41,
    can_export_word: (options.days ?? 7) === 7,
    status: options.partial ? "partial" : "completed",
    period: {
      start_date:
        options.days === 1
          ? "2026-11-01"
          : options.days === 30
            ? "2026-10-03"
            : "2026-10-26",
      end_date: "2026-11-01",
      days: options.days ?? 7,
      timezone: "Asia/Ho_Chi_Minh",
    },
    department_id: null,
    scope: { organization_id: 1, restrictions: [["organization", null]] },
    source_changed: Boolean(options.changed),
    config_changed: Boolean(options.legacy),
    requires_new_run: Boolean(options.legacy),
    captured_at: "2026-11-02T00:00:00Z",
    completed_at: "2026-11-02T00:01:00Z",
    provider: "fake",
    model: "deterministic-v3",
    is_mock: true,
    work_counts: {
      reports: 2,
      items: 4,
      completed: 4,
      in_progress: 0,
      blocked: 0,
    },
    progress: { finished: 3, total: 3 },
    result: options.readable
      ? {
          ...result(),
          ongoing: [
            {
              text: "Ghi nhận từ nguồn: Tiếp tục hoàn thiện catalogue; chưa xác nhận duyệt cuối.",
              evidence,
            },
          ],
          support: [
            { text: "Ghi nhận từ nguồn: Đang chờ báo giá lại.", evidence },
          ],
          recommendations: [
            {
              ...result().recommendations[0],
              priority: "normal",
              text: "Đề xuất: Đề xuất: Xác nhận phiên bản được duyệt",
            },
          ],
        }
      : result(options.legacy),
    employees,
    source_reports: [
      {
        id: 71,
        employee_id: 7,
        employee_name: "Nhân viên A",
        department_name: "Nội dung",
        date: "2026-11-01",
        item_ids: [711, 712],
      },
    ],
    errors: options.unknown
      ? [{ unit_key: "employee:8:1", code: "AI_OUTCOME_REVIEW_REQUIRED" }]
      : options.truncated
        ? [
            {
              unit_key: "employee:8:1",
              code: "AI_OUTPUT_TRUNCATED",
              max_output_tokens: 6000,
            },
          ]
        : options.partial
          ? [{ unit_key: "employee:8:1", code: "AI_INVALID_EVIDENCE" }]
          : [],
    interrupted_units: options.recovery
      ? [{ id: 90, employee_id: 8, unit_key: "employee:8:1" }]
      : [],
    can_retry:
      Boolean(options.partial) && !options.truncated && !options.unknown,
    can_regenerate: Boolean(options.regeneration),
    created_at: "2026-11-02T00:00:00Z",
    requested_by_name: "Người kiểm tra",
    revision: { number: 1, root_id: 41, parent_id: null },
    usage: { input_tokens: null, output_tokens: null, cost_microusd: null },
  };
}
async function setup(
  page: Page,
  options: {
    partial?: boolean;
    truncated?: boolean;
    changed?: boolean;
    legacy?: boolean;
    readable?: boolean;
    figures?: boolean;
    days?: 1 | 7 | 30;
    quantityReview?: boolean;
    unknown?: boolean;
    regeneration?: boolean;
    recovery?: boolean;
  } = {},
) {
  let run = sampleRun(options);
  const posts: { path: string; body: unknown }[] = [];
  await page.route("**/api/**", async (route) => {
    if (new URL(route.request().url()).pathname === "/api/workspaces")
      return route.fulfill({
        json: { workspaces: [{ id: "internal", home: "/", sections: [] }] },
      });
    const request = route.request(),
      url = new URL(request.url()),
      path = url.pathname;
    if (path.startsWith(root) && request.method() === "POST") {
      posts.push({
        path,
        body: request.postData() ? request.postDataJSON() : null,
      });
      run = {
        ...sampleRun({
          ...options,
          partial: false,
          truncated: false,
          changed: false,
          ...(path.endsWith("/retry-interrupted")
            ? { recovery: false, unknown: false }
            : {}),
        }),
        id: options.changed ? 42 : 41,
        reused_employee_units: options.changed ? 1 : 0,
        summary_needs_refresh: path.endsWith("/retry-interrupted"),
      };
      return route.fulfill({
        status: 202,
        json: {
          data: run,
          ...(path.endsWith("/regenerate")
            ? {
                operation: {
                  key: request.postDataJSON().idempotency_key,
                  source_analysis_id: 41,
                  reused_existing: true,
                },
              }
            : {}),
        },
      });
    }
    if (path === root + "/preview") {
      const days = Number(url.searchParams.get("days")) as 1 | 7 | 30;
      if (days !== run.period.days) run = sampleRun({ ...options, days });
      return route.fulfill({
        json: {
          data: {
            enabled: true,
            mode: "fake",
            departments: [],
            max_days_back: 365,
            work_counts: run.work_counts,
            employees: run.employees,
            source_reports: run.source_reports,
            run,
            latest_attempt: null,
          },
        },
      });
    }
    if (path === root + "/history")
      return route.fulfill({ json: { data: [run] } });
    if (path === root + "/" + run.id)
      return route.fulfill({ json: { data: run } });
    const json =
      path === "/api/auth/me"
        ? {
            id: 10001,
            name: "Người kiểm tra",
            email: "weekly@example.test",
            role: { name: "Owner" },
            organization: { id: 1, name: "KPS Test" },
            department: null,
            location: null,
          }
        : path === "/api/navigation"
          ? { items: ["ai.insights", "reports.history"] }
          : {
              data: [],
              unread_count: 0,
              meta: { total: 0, current_page: 1, last_page: 1 },
            };
    await route.fulfill({ json });
  });
  await page.goto(`/ai/insights?end=2026-11-01&days=${options.days ?? 7}`);
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  return posts;
}
const employeePanel = (page: Page, name: string) =>
  page.getByRole("region", { name: "Báo cáo AI của " + name, exact: true });

test("weekly reader downloads the displayed full, summary and selected employee reports", async ({
  page,
}) => {
  const posts = await setup(page);
  await expect(
    page.getByText("Doanh thu cá nhân trong tuần", { exact: true }),
  ).toHaveCount(0);
  await expect(page.getByText("3.500.000 đồng", { exact: true })).toHaveCount(
    0,
  );
  const urls: URL[] = [];
  await page.route("**/api/ai/work-report-analyses/41/word?**", (route) => {
    urls.push(new URL(route.request().url()));
    return route.fulfill({
      contentType:
        "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
      body: "word",
    });
  });
  async function download() {
    const [file] = await Promise.all([
      page.waitForEvent("download"),
      page.getByRole("button", { name: "Xuất Word", exact: true }).click(),
    ]);
    expect(file.suggestedFilename()).toMatch(/\.docx$/);
  }
  await download();
  await page
    .getByRole("combobox", { name: "Nội dung file Word" })
    .selectOption("summary");
  await download();
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  await expect(
    employeePanel(page, "Nhân viên A").getByText("2.000.000 đồng"),
  ).toBeVisible();
  await page.getByRole("button", { name: /^Nhân viên B / }).click();
  await expect(
    employeePanel(page, "Nhân viên B").getByText("1.500.000 đồng"),
  ).toBeVisible();
  await expect(page.getByText("2.000.000 đồng", { exact: true })).toHaveCount(
    0,
  );
  await download();
  expect(urls.map((url) => Object.fromEntries(url.searchParams))).toEqual([
    { mode: "full" },
    { mode: "summary" },
    { mode: "employee", employee_id: "8" },
  ]);
  expect(posts).toEqual([]);
});

test("admin weekly figures use the personal row display and follow the selected employee", async ({
  page,
}) => {
  const posts = await setup(page, { figures: true });
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  const first = employeePanel(page, "Nhân viên A");
  await expect(
    first.locator("dt").filter({ hasText: "Ảnh và video/Reel đã đăng" }),
  ).toBeVisible();
  await expect(
    first.locator("dd").filter({ hasText: "6 ảnh, 4 video/Reel (2 kênh)" }),
  ).toBeVisible();
  await expect(
    first.getByRole("heading", { name: "Thiết kế của Nhân viên A" }),
  ).toBeVisible();
  await expect(first.getByText("Ảnh đã tạo:", { exact: false })).toHaveCount(0);
  await first.locator("summary").filter({ hasText: "Cần làm rõ" }).click();
  await expect(
    first.getByText("Doanh thu (đồng)", { exact: true }),
  ).toBeVisible();
  await page.getByRole("button", { name: /^Nhân viên B / }).click();
  const second = employeePanel(page, "Nhân viên B");
  await expect(
    second.locator("dd").filter({ hasText: "2 ảnh, 1 video/Reel (1 kênh)" }),
  ).toBeVisible();
  await expect(
    page.getByText("6 ảnh, 4 video/Reel (2 kênh)", { exact: true }),
  ).toHaveCount(0);
  await expect(
    second.getByRole("heading", { name: "Thiết kế của Nhân viên B" }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

test("company first, structured decisions and source footer; employee selection is local and survives reload and tab changes", async ({
  page,
}) => {
  const posts = await setup(page);
  await expect(
    page.getByRole("tab", { name: "Toàn công ty", exact: true }),
  ).toHaveAttribute("aria-selected", "true");
  await expect(
    page.getByLabel("Kỳ phân tích", { exact: true }),
  ).not.toBeVisible();
  await page
    .locator("summary")
    .filter({ hasText: "Đối chiếu kết quả chiến dịch" })
    .click();
  await expect(
    page.getByText("Có căn cứ quyết định ngân sách", { exact: true }),
  ).toBeVisible();
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  await expect(
    employeePanel(page, "Nhân viên A").getByRole("heading", {
      name: "Thiết kế của Nhân viên A",
      exact: true,
    }),
  ).toBeVisible();
  await expect(
    page.getByText("Chi tiết gốc", { exact: true }),
  ).not.toBeVisible();
  await page
    .getByRole("navigation", { name: "Danh sách nhân viên", exact: true })
    .getByRole("button", { name: /Nhân viên B/ })
    .click();
  await expect(employeePanel(page, "Nhân viên B")).toBeVisible();
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(employeePanel(page, "Nhân viên B")).toBeVisible();
  await page.getByRole("tab", { name: "Toàn công ty", exact: true }).click();
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  const panel = employeePanel(page, "Nhân viên B");
  await expect(panel).toBeVisible();
  await panel.getByText("Xem căn cứ", { exact: true }).click();
  await panel
    .getByText("Chi tiết công việc theo ngày", { exact: true })
    .click();
  await expect(panel.getByText("Chi tiết gốc", { exact: true })).toBeVisible();
  expect(posts).toEqual([]);
});

test("mobile and dark reading keeps work lines and moves unconfirmed metrics into one clarification list", async ({
  page,
}) => {
  await page.setViewportSize({ width: 375, height: 812 });
  const posts = await setup(page);
  await page.evaluate(() => document.documentElement.classList.add("dark"));
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  await page.getByLabel("Chọn nhân viên", { exact: true }).selectOption("8");
  const panel = employeePanel(page, "Nhân viên B");
  await expect(
    panel.getByRole("heading", {
      name: "Thiết kế của Nhân viên B",
      exact: true,
    }),
  ).toBeVisible();
  await expect(
    panel.getByRole("heading", {
      name: "Đăng bài của Nhân viên B",
      exact: true,
    }),
  ).toBeVisible();
  await expect(
    panel.getByText("Doanh thu (đồng)", { exact: true }),
  ).not.toBeVisible();
  await panel.getByText("Cần làm rõ · 1", { exact: true }).click();
  await expect(
    panel.getByText("Doanh thu (đồng)", { exact: true }),
  ).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= window.innerWidth,
    ),
  ).toBe(true);
  expect(posts).toEqual([]);
});

test("explicit failed-part retry preserves selected employee and does not recreate the period", async ({
  page,
}) => {
  const posts = await setup(page, { partial: true });
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  await page
    .getByRole("navigation", { name: "Danh sách nhân viên", exact: true })
    .getByRole("button", { name: /Nhân viên B/ })
    .click();
  await expect(
    employeePanel(page, "Nhân viên B").getByText(/Chưa có tổng hợp AI/),
  ).toBeVisible();
  await page
    .getByRole("button", {
      name: "Thử lại phần lỗi (có thể phát sinh phí)",
      exact: true,
    })
    .click();
  await expect(
    employeePanel(page, "Nhân viên B").getByRole("heading", {
      name: "Tổng hợp từ báo cáo",
      exact: true,
    }),
  ).toBeVisible();
  expect(posts.map((post) => post.path)).toEqual([root + "/41/retry"]);
});

test("changed source uses explicit update and reports employee reuse", async ({
  page,
}) => {
  const posts = await setup(page, { changed: true });
  await page
    .getByRole("button", { name: "Cập nhật theo dữ liệu mới", exact: true })
    .click();
  await expect(
    page.getByText("Đã dùng lại 1 phần nhân viên không thay đổi.", {
      exact: true,
    }),
  ).toBeVisible();
  expect(posts).toEqual([
    {
      path: root,
      body: {
        end_date: "2026-11-01",
        days: 7,
        department_id: null,
        start_date: "2026-10-26",
      },
    },
  ]);
});

test("older result remains readable without fabricated decision fields or automatic AI calls", async ({
  page,
}) => {
  const posts = await setup(page, { legacy: true });
  await page
    .locator("summary")
    .filter({ hasText: "Đối chiếu kết quả chiến dịch" })
    .click();
  await expect(page.getByText(/Bản cũ chưa lưu chi tiết/)).toBeVisible();
  await expect(page.getByText("Cách kiểm chứng", { exact: true })).toHaveCount(
    0,
  );
  await page.getByRole("tab", { name: "Báo cáo nguồn", exact: true }).click();
  await expect(
    page.getByRole("link", { name: /Nhân viên A.*Báo cáo #71/ }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

for (const days of [1, 7] as const) {
  test(`${days}-day company report uses the approved form, plain decisions and expandable source evidence`, async ({
    page,
  }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const posts = await setup(page, { readable: true, days });
    const headings = [
      "1. Kết quả trong kỳ",
      "2. Công việc đang tiếp tục",
      "3. Vướng mắc cần theo dõi",
      "4. Việc cần xem xét và quyết định",
    ];
    for (const name of headings)
      await expect(
        page.getByRole("heading", { name, exact: true }),
      ).toBeVisible();
    await expect(
      page.getByText(
        days === 7
          ? "Ghi nhận từ nguồn: Tiếp tục hoàn thiện catalogue; chưa xác nhận duyệt cuối."
          : "Nhân viên A — Tiếp tục hoàn thiện catalogue; chưa xác nhận duyệt cuối.",
        { exact: true },
      ),
    ).toBeVisible();
    await expect(
      page
        .locator("summary")
        .filter({ hasText: "Xác nhận phiên bản được duyệt" }),
    ).toBeVisible();
    if (days === 7) {
      await expect(
        page.getByText(result().overview[0].text, { exact: true }),
      ).toBeVisible();
      await expect(
        page.locator("summary").filter({
          hasText: "Đề xuất: Đề xuất: Xác nhận phiên bản được duyệt",
        }),
      ).toBeVisible();
    } else {
      await expect(
        page.getByText(
          /Nhận xét có căn cứ:|Ghi nhận từ nguồn:|Đề xuất: Đề xuất:/,
        ),
      ).not.toBeVisible();
    }
    const sources = page
      .locator("footer")
      .filter({ has: page.getByText("Xem căn cứ", { exact: true }) });
    await expect(
      sources.getByRole("link", { name: /Nhân viên A.*Báo cáo #71/ }),
    ).not.toBeVisible();
    await page.getByText("Xem căn cứ", { exact: true }).click();
    await expect(
      page.getByRole("link", { name: /Nhân viên A.*Báo cáo #71/ }),
    ).toBeVisible();
    await page
      .locator("summary")
      .filter({ hasText: "Xác nhận phiên bản được duyệt" })
      .click();
    await expect(
      page.getByText("Có căn cứ quyết định ngân sách", { exact: true }),
    ).toBeVisible();
    expect(
      await page.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth,
      ),
    ).toBe(true);
    expect(posts).toEqual([]);
  });
}

test("output truncation shows the saved limit without a misleading permission error or paid retry", async ({
  page,
}) => {
  const posts = await setup(page, { partial: true, truncated: true });
  await expect(
    page.getByText(/AI đã chạm giới hạn đầu ra 6000 token/),
  ).toBeVisible();
  await expect(
    page.getByText(/Kiểm tra quyền, cấu hình và nhật ký trạng thái/),
  ).not.toBeVisible();
  await expect(
    page.getByRole("button", {
      name: "Thử lại phần lỗi (có thể phát sinh phí)",
      exact: true,
    }),
  ).not.toBeVisible();
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  await expect(
    employeePanel(page, "Nhân viên A").getByRole("heading", {
      name: "Tổng hợp từ báo cáo",
      exact: true,
    }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

test("three period tabs retain selected ranges and switching never creates AI work", async ({
  page,
}) => {
  const posts = await setup(page, { days: 1 });
  const daily = page.getByRole("button", { name: "Ngày", exact: true });
  const weekly = page.getByRole("button", { name: "Tuần", exact: true });
  const monthly = page.getByRole("button", { name: "Tháng", exact: true });
  await expect(daily).toHaveAttribute("aria-current", "page");
  await expect(
    page.getByRole("heading", { name: "Phân tích AI", exact: true }),
  ).toBeVisible();
  for (const name of [
    "Toàn công ty",
    "Theo nhân viên",
    "Lịch sử phân tích",
    "Báo cáo nguồn",
  ])
    await expect(page.getByRole("tab", { name, exact: true })).toBeVisible();
  await weekly.click();
  await expect(weekly).toHaveAttribute("aria-current", "page");
  await monthly.click();
  await expect(monthly).toHaveAttribute("aria-current", "page");
  await expect(page).toHaveURL(/view=month/);
  await daily.click();
  await expect(daily).toHaveAttribute("aria-current", "page");
  await expect(page).toHaveURL(/view=daily&end=2026-11-01&days=1/);
  await page.goBack();
  await expect(monthly).toHaveAttribute("aria-current", "page");
  expect(posts).toEqual([]);
});

test("legacy daily date and saved one-day mail links open the same reader without creating AI work", async ({
  page,
}) => {
  const posts = await setup(page, { days: 1 });
  await page.goto("/ai/insights?view=daily&date=2026-11-01");
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  await expect(
    page.getByRole("button", { name: "Ngày", exact: true }),
  ).toHaveAttribute("aria-current", "page");
  await page.goto("/ai/insights?analysis=41&end=2026-11-01&days=1");
  await page.reload();
  await expect(
    page.getByRole("button", { name: "Ngày", exact: true }),
  ).toHaveAttribute("aria-current", "page");
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

test("a saved run owns its period when a historical link omits or carries the wrong mode", async ({
  page,
}) => {
  const posts = await setup(page, { days: 1 });
  await page.goto("/ai/insights?analysis=41");
  await expect(page).toHaveURL(/view=daily&analysis=41&end=2026-11-01&days=1/);
  await expect(
    page.getByRole("button", { name: "Ngày", exact: true }),
  ).toHaveAttribute("aria-current", "page");
  await page.reload();
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

test("manual daily creation uses the one-day engine and does not request a daily-document batch", async ({
  page,
}) => {
  const posts = await setup(page, { days: 1 });
  await page
    .getByRole("button", { name: "Tạo / mở phân tích", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  expect(posts).toEqual([
    {
      path: root,
      body: {
        end_date: "2026-11-01",
        days: 1,
        department_id: null,
        start_date: "2026-11-01",
      },
    },
  ]);
});

test("selecting a weekly result from shared daily history activates the period tab and keeps that saved result", async ({
  page,
}) => {
  const posts = await setup(page, { days: 1 });
  const weekly = { ...sampleRun(), id: 42 };
  await page.route("**/api/ai/work-report-analyses/history", (route) =>
    route.fulfill({ json: { data: [weekly] } }),
  );
  await page.route("**/api/ai/work-report-analyses/42", (route) =>
    route.fulfill({ json: { data: weekly } }),
  );
  await page
    .getByRole("tab", { name: "Lịch sử phân tích", exact: true })
    .click();
  await page.getByRole("button", { name: "Xem kết quả", exact: true }).click();
  await expect(page).toHaveURL(/analysis=42&end=2026-11-01&days=7/);
  await expect(
    page.getByRole("button", { name: "Tuần", exact: true }),
  ).toHaveAttribute("aria-current", "page");
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  expect(posts).toEqual([]);
});

test("manager sees the reason and source of an unconfirmed work quantity", async ({
  page,
}) => {
  const posts = await setup(page, { quantityReview: true });
  await page.getByRole("tab", { name: "Theo nhân viên", exact: true }).click();
  const panel = employeePanel(page, "Nhân viên A");
  await panel.getByText("Cần làm rõ · 2", { exact: true }).click();
  await expect(
    panel.getByText(
      "Chưa rõ đơn vị, phạm vi hoặc đây có phải kết quả riêng. Cần đối chiếu các đầu việc nguồn trước khi chốt tổng.",
      { exact: true },
    ),
  ).toBeVisible();
  await panel.getByText("Xem số liệu và căn cứ", { exact: true }).click();
  await expect(
    panel.getByRole("link", { name: /Báo cáo #71 · Đầu việc #711/ }).first(),
  ).toHaveAttribute("href", "/reports/71#work-item-711");
  await expect(
    panel.getByText("Số lượng ghi rõ trong báo cáo", { exact: true }),
  ).toBeVisible();
  expect(posts).toHaveLength(0);
});

test("regenerating identical content reopens the completed result with a clear free-reuse notice", async ({
  page,
}) => {
  const posts = await setup(page, { regeneration: true });
  await page
    .getByRole("button", { name: "Tạo bản phân tích mới", exact: true })
    .click();
  const modal = page.getByRole("dialog");
  await expect(
    modal.getByText(/Cùng dữ liệu, cấu hình và góp ý/),
  ).toBeVisible();
  await modal
    .getByRole("button", { name: "Xác nhận tạo bản mới", exact: true })
    .click();
  await expect(modal).toBeHidden();
  await expect(
    page.getByRole("status").filter({
      hasText: "Đã mở bản phân tích cùng nội dung; không tạo thêm lượt gọi AI.",
    }),
  ).toBeVisible();
  await expect(page).toHaveURL(/analysis=41/);
  expect(posts.map((post) => post.path)).toEqual([root + "/41/regenerate"]);
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
});

for (const days of [1, 7, 30] as const) {
  test(`${days}-day ambiguous outcome explains the cost guard without offering a paid retry`, async ({
    page,
  }) => {
    const posts = await setup(page, { days, partial: true, unknown: true });
    await expect(
      page.getByText(
        "Kết quả lượt gọi trước chưa xác định. Hệ thống đã chặn gọi lại để tránh phí lặp; cần đối chiếu nhật ký trước khi xử lý tiếp.",
        { exact: false },
      ),
    ).toBeVisible();
    await expect(
      page.getByRole("button", {
        name: "Thử lại phần lỗi (có thể phát sinh phí)",
        exact: true,
      }),
    ).toBeHidden();
    await page.getByRole("button", { name: "Tải lại", exact: true }).click();
    expect(posts).toHaveLength(0);
  });
}

test("interrupted recovery requires explicit consent, sends one scoped request and keeps the saved summary", async ({
  page,
}) => {
  const posts = await setup(page, {
    partial: true,
    unknown: true,
    recovery: true,
  });
  const open = page.getByRole("button", {
    name: "Khôi phục phần bị gián đoạn: Nhân viên B",
  });
  await open.click();
  const dialog = page.getByRole("dialog", {
    name: "Khôi phục báo cáo của Nhân viên B",
  });
  const confirm = dialog.getByRole("button", {
    name: "Xác nhận khôi phục",
    exact: true,
  });
  await expect(confirm).toBeDisabled();
  await dialog.getByRole("button", { name: "Hủy", exact: true }).click();
  expect(posts).toHaveLength(0);
  await open.click();
  await dialog.getByRole("checkbox").check();
  await confirm.click();
  await expect(dialog).not.toBeVisible();
  await expect(
    page.getByText(
      /Bản tổng hợp hiện có chưa được cập nhật từ phần nhân viên khôi phục/,
    ),
  ).toBeVisible();
  expect(posts).toHaveLength(1);
  expect(posts[0].path).toBe(root + "/41/retry-interrupted");
  expect(posts[0].body).toMatchObject({ unit_id: 90, acknowledge_cost: true });
  expect(
    (posts[0].body as { idempotency_key: string }).idempotency_key,
  ).toMatch(/^[a-f0-9-]{36}$/);
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Tải lại", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "1. Kết quả trong kỳ", exact: true }),
  ).toBeVisible();
  expect(posts).toHaveLength(1);
});
