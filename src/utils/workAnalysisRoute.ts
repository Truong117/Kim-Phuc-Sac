import type { AnalysisFilters } from "@/types/workReportAnalysis";
import { addDaysToDateOnly, isDateOnly, parseDateOnly } from "./dateOnly";

export type AnalysisMode = "day" | "week" | "month";
const positiveId = (value: string | null): number | null => {
  if (!value || !/^[1-9]\d*$/.test(value)) return null;
  const id = Number(value);
  return Number.isSafeInteger(id) ? id : null;
};
export function workAnalysisRoute(params: URLSearchParams, today: string) {
  const view = params.get("view");
  const mode: AnalysisMode =
    view === "month"
      ? "month"
      : view === "daily" || view === "day" || params.get("days") === "1"
        ? "day"
        : view === "week" ||
            !params.has("days") ||
            params.get("days") === "7" ||
            (!params.has("start") &&
              !["30", "31"].includes(params.get("days") ?? ""))
          ? "week"
          : "month";
  const daily = mode === "day";
  const rawEnd =
    params.get("end") ??
    params.get("end_date") ??
    (daily ? params.get("date") : null);
  let end =
    rawEnd && isDateOnly(rawEnd) ? rawEnd : addDaysToDateOnly(today, -1);
  let days = daily ? 1 : mode === "week" ? 7 : Number(params.get("days") ?? 30);
  const start = params.get("start");
  if (mode === "month" && !rawEnd && !params.has("days")) {
    end = addDaysToDateOnly(today.slice(0, 7) + "-01", -1);
    days = parseDateOnly(end)!.getUTCDate();
  }
  if (mode === "month" && start && isDateOnly(start) && isDateOnly(end))
    days =
      Math.round(
        (parseDateOnly(end)!.getTime() - parseDateOnly(start)!.getTime()) /
          86400000,
      ) + 1;
  if (!Number.isInteger(days) || days < 1 || days > 31)
    days = mode === "month" ? 30 : 7;
  const filters: AnalysisFilters = {
    end_date: end,
    days,
    department_id: positiveId(params.get("department")),
  };
  return {
    daily,
    mode,
    filters,
    historyId: positiveId(params.get("analysis")),
  };
}
export function workAnalysisSearch(
  filters: AnalysisFilters,
  analysisId?: number,
  mode?: AnalysisMode,
) {
  return new URLSearchParams({
    ...(mode
      ? { view: mode === "day" ? "daily" : mode }
      : filters.days === 1
        ? { view: "daily" }
        : filters.days !== 7
          ? { view: "month" }
          : {}),
    ...(mode === "month"
      ? { start: addDaysToDateOnly(filters.end_date, 1 - filters.days) }
      : {}),
    ...(analysisId ? { analysis: String(analysisId) } : {}),
    end: filters.end_date,
    days: String(filters.days),
    ...(filters.department_id
      ? { department: String(filters.department_id) }
      : {}),
  });
}
