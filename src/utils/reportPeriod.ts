import {
  addDaysToDateOnly,
  dateOnlyFromParts,
  isDateOnly,
  parseDateOnly,
} from "./dateOnly";

export type ReportMode = "day" | "week" | "month";
export interface ReportRange {
  start: string;
  end: string;
}
export const reportRangeDays = ({ start, end }: ReportRange): number => {
  if (!isDateOnly(start) || !isDateOnly(end)) return 0;
  return (
    Math.round(
      (parseDateOnly(end)!.getTime() - parseDateOnly(start)!.getTime()) /
        86_400_000,
    ) + 1
  );
};
export const reportWeek = (value: string): ReportRange => {
  const day = parseDateOnly(value)?.getUTCDay() ?? 6;
  const start = addDaysToDateOnly(value, -day);
  return { start, end: addDaysToDateOnly(start, 6) };
};
export const previousReportMonth = (today: string): ReportRange => {
  const first = today.slice(0, 7) + "-01";
  const end = addDaysToDateOnly(first, -1);
  return { start: end.slice(0, 7) + "-01", end };
};
export const defaultReportRange = (
  mode: ReportMode,
  today: string,
): ReportRange => {
  if (mode === "month") return previousReportMonth(today);
  const end =
    mode === "day"
      ? addDaysToDateOnly(today, -1)
      : addDaysToDateOnly(
          today,
          -(((parseDateOnly(today)?.getUTCDay() ?? 6) + 1) % 7),
        );
  return { start: mode === "day" ? end : addDaysToDateOnly(end, -6), end };
};
export const isFullReportMonth = (range: ReportRange): boolean => {
  const d = parseDateOnly(range.start);
  if (!d || d.getUTCDate() !== 1) return false;
  const next = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1));
  return (
    range.end ===
    addDaysToDateOnly(
      dateOnlyFromParts(next.getUTCFullYear(), next.getUTCMonth(), 1),
      -1,
    )
  );
};
