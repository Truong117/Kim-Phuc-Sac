import { expect, test } from "@playwright/test";

const lists = [
  { path: "/reports", api: "/api/reports", search: "#report-search" },
  { path: "/tasks", api: "/api/tasks", search: "#task-search" },
  { path: "/employees", api: "/api/users", search: "#employee-search" },
];
const hidden = { visible: false, options: [] };
const actions = { can_create: false };

function listPage(api: string, page: number, name: string) {
  const user = { id: 1, name, email: "user@example.test", is_active: true };
  const row =
    api === "/api/reports"
      ? {
          id: 1,
          report_date: "2026-12-01",
          employee: user,
          counts: { items: 1, completed: 1, comments: 0 },
          overall_status: "COMPLETED",
        }
      : api === "/api/tasks"
        ? {
            id: 1,
            title: name,
            assignee: { name: "Test" },
            due_date: "2026-12-01",
            status: "IN_PROGRESS",
            priority: "MEDIUM",
          }
        : user;
  return {
    data: [row],
    actions,
    summary: {},
    meta: { current_page: page, last_page: 2, per_page: 20, total: 21 },
  };
}

for (const { path, api, search } of lists) {
  test(`${path} loads once, batches filters with paging and allows manual retry`, async ({
    page,
  }) => {
    const queries: string[] = [];
    const references: string[] = [];
    let release!: () => void;
    const firstResponse = new Promise<void>((resolve) => {
      release = resolve;
    });
    let failNext = false;
    await page.clock.install({ time: new Date("2026-12-01T03:00:00Z") });
    await page.clock.pauseAt(new Date("2026-12-01T03:01:00Z"));
    await page.route("**/api/**", async (route) => {
      const { pathname, searchParams } = new URL(route.request().url());
      if (pathname === api) {
        const current = Number(searchParams.get("page"));
        const query = searchParams.get("search") ?? "all";
        const name = `${current}-${query}`;
        queries.push(name);
        await firstResponse;
        if (failNext) {
          failNext = false;
          return route.fulfill({ status: 500, json: {} });
        }
        return route.fulfill({ json: listPage(api, current, name) });
      }
      if (pathname.includes("/reference")) references.push(pathname);
      const responses: Record<string, unknown> = {
        "/api/auth/me": { id: 1, name: "Test", email: "admin@example.test" },
        "/api/navigation": { items: ["reports.history", "tasks", "employees"] },
        "/api/workspaces": {
          workspaces: [{ id: "internal", home: "/", sections: [] }],
        },
        [api + "/references"]: {
          data: {
            employees: hidden,
            departments: hidden,
            locations: hidden,
            actions,
          },
        },
      };
      return route.fulfill({
        json: responses[pathname] ?? { data: [], unread_count: 0 },
      });
    });

    await page.goto(path);
    const input = page.locator(search);
    const next = page.getByRole("button", { name: "Sau", exact: true });
    const reset = page.getByRole("button", { name: /^(Làm mới|Xóa bộ lọc)$/ });
    const row = (name: string) =>
      page.getByRole("row").filter({ hasText: name });
    await expect(input).toBeVisible();
    await expect.poll(() => queries.length).toBeGreaterThan(0);
    // Vite dev can also expose StrictMode's immediately cancelled first mount.
    // Only count that before advancing time. The preview build must load once.
    const initialQueries = queries.splice(0);
    // Keep the first GET in flight past the debounce deadline.
    await page.clock.fastForward(500);
    release();
    await expect(row("1-all")).toBeVisible();
    if (process.env.CI_BROWSER_PREBUILT === "true") {
      expect(initialQueries).toEqual(["1-all"]);
    } else {
      expect(initialQueries.length).toBeLessThanOrEqual(2);
    }
    expect(queries).toEqual([]);
    const initialReferences = [...references];

    await next.click();
    await expect(row("2-all")).toBeVisible();
    await input.fill("a");
    await page.clock.fastForward(150);
    await input.fill("abc");
    await page.clock.fastForward(350);
    await expect(row("1-abc")).toBeVisible();
    expect(queries).toEqual(["2-all", "1-abc"]);

    await next.click();
    await expect(row("2-abc")).toBeVisible();
    await reset.click();
    await page.clock.fastForward(350);
    await expect(row("1-all")).toBeVisible();
    expect(queries.splice(0)).toEqual(["2-all", "1-abc", "2-abc", "1-all"]);

    // Reset a pending edit on page two when the applied filters are still empty.
    await next.click();
    await expect(row("2-all")).toBeVisible();
    await input.fill("pending");
    await reset.click();
    await page.clock.fastForward(350);
    await expect(row("1-all")).toBeVisible();
    expect(queries).toEqual(["2-all", "1-all"]);
    expect(references).toEqual(initialReferences);

    failNext = true;
    await input.fill("retry");
    await page.clock.fastForward(350);
    await page.getByRole("button", { name: "Thử lại", exact: true }).click();
    await expect(row("1-retry")).toBeVisible();
    expect(queries).toEqual(["2-all", "1-all", "1-retry", "1-retry"]);
  });
}
