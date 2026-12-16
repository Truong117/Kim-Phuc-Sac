import { defineConfig, devices } from "@playwright/test";

export default defineConfig({
  testDir: ".",
  testMatch: "website-leads-ui.spec.ts",
  workers: 1,
  fullyParallel: false,
  forbidOnly: true,
  timeout: 45_000,
  reporter: "list",
  outputDir: "../test-results/website-leads",
  use: {
    ...devices["Desktop Chrome"],
    channel: "chrome",
    baseURL: "http://127.0.0.1:5177",
    screenshot: "only-on-failure",
    trace: "retain-on-failure",
  },
});
