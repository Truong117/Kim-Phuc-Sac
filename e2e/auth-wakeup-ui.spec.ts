import { expect, test, type Page } from "@playwright/test";

const session = "GET /api/auth/me";
const csrf = "GET /sanctum/csrf-cookie";
const login = "POST /api/auth/login";
const waking = "Máy chủ có thể đang khởi động";

async function mockAuthStartup(page: Page, statuses: (number | "hang")[]) {
  const requests: string[] = [];
  await page.clock.install();
  await page.route(/\/(?:api|sanctum)\//, (route) => {
    const request = route.request();
    requests.push(request.method() + " " + new URL(request.url()).pathname);
    const status = statuses.shift() ?? 501;
    if (status === "hang") return; // Let the app abort a stalled request.
    return route.fulfill(status === 204 ? { status } : { status, json: {} });
  });
  return requests;
}

async function submitCredentials(page: Page) {
  await page.goto("/login");
  await page.locator("#email").fill("wakeup@example.test");
  await page.locator("#password").fill("Synthetic-test-password");
  await page.locator('form button[type="submit"]').click();
}

test("a stalled session check displays a wake-up notice and times out", async ({
  page,
}) => {
  const requests = await mockAuthStartup(page, ["hang", 401]);
  await page.goto("/login");
  await expect.poll(() => requests.length).toBe(1);
  await expect(page.getByText(waking)).toBeHidden();
  await page.clock.fastForward(3_100);
  await expect(page.getByText(waking)).toBeVisible();
  expect(requests).toEqual([session]);
  await page.clock.fastForward(17_000);
  await page.clock.fastForward(5_100);
  await expect(page.locator("#email")).toBeVisible();
  expect(requests).toEqual([session, session]);
});

test("protected routes wait for the server before redirecting anonymous users", async ({
  page,
}) => {
  const requests = await mockAuthStartup(page, [503, 401]);
  await page.goto("/reports/new");
  await expect(page.getByText(waking)).toBeVisible();
  await expect(page).toHaveURL(/\/reports\/new$/);
  await page.clock.fastForward(6_000);
  await expect(page.locator("#email")).toBeVisible();
  await expect(page.getByText(waking)).toBeHidden();
  await page.clock.fastForward(120_000);
  expect(requests).toEqual([session, session]);
});

test("a slow sign-in retries CSRF but never replays a failed password POST", async ({
  page,
}) => {
  const requests = await mockAuthStartup(page, [401, 503, 204, 503]);
  await submitCredentials(page);
  await expect(page.getByText(waking)).toBeVisible();
  await expect(page.locator('form button[type="submit"]')).toBeDisabled();
  expect(requests).toEqual([session, csrf]);
  await page.clock.fastForward(6_000);
  await expect(page.getByRole("alert")).toBeVisible();
  await expect(page.getByText(waking)).toBeHidden();
  await expect(page.locator("#email")).toHaveValue("wakeup@example.test");
  await page.clock.fastForward(120_000);
  expect(requests).toEqual([session, csrf, csrf, login]);
});

for (const status of [422, 429]) {
  test(`CSRF ${status} stops sign-in without retrying or sending credentials`, async ({
    page,
  }) => {
    const requests = await mockAuthStartup(page, [401, status]);
    await submitCredentials(page);
    await expect(page.getByRole("alert")).toBeVisible();
    await page.clock.fastForward(120_000);
    expect(requests).toEqual([session, csrf]);
  });
}

test("automatic retries stop and a manual retry rechecks only the session", async ({
  page,
}) => {
  const requests = await mockAuthStartup(page, [...Array(6).fill(503), 401]);
  await page.goto("/login");
  await expect(page.getByText(waking)).toBeVisible();
  const retry = page.getByRole("button", { name: "Thử lại", exact: true });
  // Advance in short steps so each intercepted fetch can finish between timers.
  await expect
    .poll(
      async () => {
        await page.clock.fastForward(3_000);
        return retry.isVisible();
      },
      { intervals: [80] },
    )
    .toBe(true);
  await page.clock.fastForward(120_000);
  expect(requests).toEqual(Array(6).fill(session));
  await retry.click();
  await expect(page.locator("#email")).toBeVisible();
  expect(requests).toEqual(Array(7).fill(session));
});
