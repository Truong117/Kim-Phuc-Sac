import { defineConfig, devices } from "@playwright/test";
import { browserSpecs } from "./tools/ci/browser-suites.mjs";

// Isolated UI tests: all API calls are intercepted; no database or real login.
export default defineConfig({
  testDir: "./e2e",
  testMatch: [...browserSpecs],
  fullyParallel: true,
  workers: 1,
  // One worker per CI shard; the workflow splits full coverage across four jobs.
  globalTimeout: process.env.CI ? 8 * 60 * 1000 : undefined,
  timeout: 45_000,
  expect: { timeout: 10_000 },
  reporter: "list",
  outputDir: "test-results/report-validation",
  use: {
    ...devices["Desktop Chrome"],
    baseURL: "http://127.0.0.1:5176",
    screenshot: "only-on-failure",
    trace: "retain-on-failure",
  },
  webServer: {
    command:
      process.env.CI_BROWSER_PREBUILT === "true"
        ? "npm run preview -- --host 127.0.0.1 --port 5176 --strictPort"
        : "npm run dev -- --host 127.0.0.1 --port 5176 --strictPort",
    url: "http://127.0.0.1:5176",
    env: {
      VITE_API_BASE_URL: "/",
      VITE_SPA_UI_PREVIEW_ENABLED: process.env.SPA_UI_TEST_ENABLED ?? "true",
      VITE_WEBSITE_LEADS_ENABLED: "true",
    },
    reuseExistingServer: !process.env.CI,
  },
});
