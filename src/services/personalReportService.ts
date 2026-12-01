import { apiRequest } from "./apiClient";
import type { PersonalWeeklyReport } from "@/types/personalWeeklyReport";
import type { ReportRange } from "@/utils/reportPeriod";

export const getPersonalReportPeriods = async (signal?: AbortSignal) =>
  (
    await apiRequest<{ data: PersonalWeeklyReport["period"][] }>(
      "/api/reports/my-summary/periods",
      { signal, cache: "no-store" },
    )
  ).data;
export const getPersonalReport = async (
  range: ReportRange,
  signal?: AbortSignal,
) =>
  (
    await apiRequest<{ data: PersonalWeeklyReport }>(
      `/api/reports/my-summary?${new URLSearchParams({ start_date: range.start, end_date: range.end })}`,
      { signal, cache: "no-store" },
    )
  ).data;
