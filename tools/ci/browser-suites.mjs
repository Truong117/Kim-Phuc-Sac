// The isolated browser suite registry is shared by Playwright and CI selection.
// Adding a suite here opts it into full runs; domain selection stays fail-closed.
export const criticalSmokeSpec = "critical-smoke-ui.spec.ts";

export const browserSpecs = Object.freeze([
  "auth-wakeup-ui.spec.ts",
  "spa-ui.spec.ts",
  "crm-ui.spec.ts",
  "report-validation-ui.spec.ts",
  "dashboard-weekly-reporting-ui.spec.ts",
  "report-holidays-ui.spec.ts",
  "locked-report-amendment-ui.spec.ts",
  "task-report-progress-ui.spec.ts",
  "task-progress-reconciliation-ui.spec.ts",
  "facebook-post-picker-ui.spec.ts",
  "facebook-analytics-ui.spec.ts",
  "daily-document-reader-ui.spec.ts",
  "weekly-ai-reader-ui.spec.ts",
  "personal-weekly-report-ui.spec.ts",
  "report-period-tabs-ui.spec.ts",
  "reported-sales-totals-ui.spec.ts",
  "ai-costs-ui.spec.ts",
  "ai-cost-alerts-ui.spec.ts",
  "personal-report-mail-ui.spec.ts",
  "integrations-persistence-ui.spec.ts",
  "social-metrics-ui.spec.ts",
  "mail-foundation-ui.spec.ts",
  "mail-compose-ui.spec.ts",
  "mail-history-ui.spec.ts",
  "report-automation-monitor-ui.spec.ts",
  "reminder-mail-test-ui.spec.ts",
  "website-leads-ui.spec.ts",
  criticalSmokeSpec,
]);
