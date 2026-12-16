export const navigationKeys = [
  "dashboard",
  "reports.new",
  "reports.history",
  "tasks",
  "weekly-plans",
  "customers",
  "website-leads",
  "products",
  "orders",
  "ai.dashboard",
  "ai.insights",
  "ai.costs",
  "ai.assistant",
  "employees",
  "integrations",
  "social.analytics",
  "settings",
] as const;

export type NavigationKey = (typeof navigationKeys)[number];

export const isNavigationKey = (value: unknown): value is NavigationKey =>
  typeof value === "string" && navigationKeys.includes(value as NavigationKey);
