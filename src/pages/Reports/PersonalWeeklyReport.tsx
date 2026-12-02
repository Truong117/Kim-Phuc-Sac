import ReportedSalesFigures from "@/components/reports/ReportedSalesFigures";
import { useEffect, useRef, useState } from "react";
import { useSearchParams } from "react-router";
import { useTranslation } from "react-i18next";
import PageMeta from "@/components/common/PageMeta";
import PageBreadCrumb from "@/components/common/PageBreadCrumb";
import ComponentCard from "@/components/common/ComponentCard";
import Button from "@/components/ui/button/Button";
import Select from "@/components/form/Select";
import Label from "@/components/form/Label";
import ReportPeriodTabs from "@/components/reports/ReportPeriodTabs";
import ReportPeriodPicker from "@/components/reports/ReportPeriodPicker";
import PersonalWeeklyReportContent from "@/components/reports/PersonalWeeklyReportContent";
import { ApiServiceError } from "@/services/apiClient";
import {
  getPersonalReport,
  getPersonalReportPeriods,
} from "@/services/personalReportService";
import type { PersonalWeeklyReport as Report } from "@/types/personalWeeklyReport";
import {
  addDaysToDateOnly,
  dateOnlyInTimeZone,
  formatDateOnly,
} from "@/utils/dateOnly";
import {
  defaultReportRange,
  reportRangeDays,
  type ReportMode,
  type ReportRange,
} from "@/utils/reportPeriod";
import {
  workAnalysisRoute,
  workAnalysisSearch,
} from "@/utils/workAnalysisRoute";

export default function PersonalWeeklyReport() {
  const { t } = useTranslation("common", { keyPrefix: "personalWeeklyReport" });
  const [params, setParams] = useSearchParams();
  const today = dateOnlyInTimeZone();
  const parsed = workAnalysisRoute(params, today);
  const mode = parsed.mode;
  const [periods, setPeriods] = useState<Report["period"][] | null>(null);
  const [periodError, setPeriodError] = useState(false);
  const [periodVersion, setPeriodVersion] = useState(0);
  const defaultRange = defaultReportRange(mode, today);
  const matching =
    periods?.filter((p) =>
      mode === "day"
        ? p.days === 1
        : mode === "week"
          ? p.days === 7
          : ![1, 7].includes(p.days),
    ) ?? [];
  const savedDefault = matching[0];
  const range =
    params.has("end") || params.has("end_date")
      ? {
          start: addDaysToDateOnly(
            parsed.filters.end_date,
            1 - parsed.filters.days,
          ),
          end: parsed.filters.end_date,
        }
      : savedDefault
        ? { start: savedDefault.start_date, end: savedDefault.end_date }
        : defaultRange;
  const previous = useRef<Partial<Record<ReportMode, ReportRange>>>({});
  const setRange = (value: ReportRange, nextMode: ReportMode = mode) => {
    const query = workAnalysisSearch(
      {
        end_date: value.end,
        days: reportRangeDays(value),
        department_id: null,
      },
      undefined,
      nextMode,
    );
    query.set("end_date", value.end);
    query.delete("end");
    setParams(query);
  };
  const reloadPeriods = () => setPeriodVersion((value) => value + 1);
  useEffect(() => {
    const controller = new AbortController();
    getPersonalReportPeriods(controller.signal)
      .then((available) => {
        if (!controller.signal.aborted) {
          setPeriods(available);
          setPeriodError(false);
        }
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setPeriods([]);
          setPeriodError(true);
        }
      });
    return () => controller.abort();
  }, [periodVersion]);
  return (
    <>
      <PageMeta
        title={`${t("title")} | KIM PHỤC SẮC`}
        description={t("subtitle")}
      />
      <PageBreadCrumb pageTitle={t("title")} />
      <div className="space-y-5 kps-ai-theme">
        <ReportPeriodTabs
          mode={mode}
          onChange={(nextMode) => {
            previous.current[mode] = range;
            setRange(
              previous.current[nextMode] ?? defaultReportRange(nextMode, today),
              nextMode,
            );
          }}
        />
        <ComponentCard title={t("choosePeriod")}>
          <p className="mb-4 text-sm leading-6 text-gray-600 dark:text-gray-300">
            {t("subtitle")}
          </p>
          {matching.length > 0 && (
            <div className="mb-4 max-w-lg">
              <Label htmlFor="personal-saved-period">{t("savedPeriods")}</Label>
              <Select
                id="personal-saved-period"
                value={
                  matching.some(
                    (p) =>
                      p.start_date === range.start && p.end_date === range.end,
                  )
                    ? mode === "month"
                      ? range.start + ":" + range.end
                      : range.end
                    : ""
                }
                placeholder={t("selectPeriod")}
                onChange={(value) => {
                  const p = matching.find(
                    (p) =>
                      (mode === "month"
                        ? p.start_date + ":" + p.end_date
                        : p.end_date) === value,
                  );
                  if (p) setRange({ start: p.start_date, end: p.end_date });
                }}
                options={matching.map((p) => ({
                  value:
                    mode === "month"
                      ? p.start_date + ":" + p.end_date
                      : p.end_date,
                  label: t("period", {
                    start: formatDateOnly(p.start_date),
                    end: formatDateOnly(p.end_date),
                  }),
                }))}
              />
            </div>
          )}
          {periodError && (
            <div
              role="alert"
              className="mb-4 text-sm text-warning-700 dark:text-warning-300"
            >
              <p>{t("periodsError")}</p>
              <Button variant="outline" onClick={reloadPeriods}>
                {t("reloadPeriods")}
              </Button>
            </div>
          )}
          {mode === "week" && (
            <div className="mb-3 flex flex-wrap gap-2">
              <Button
                variant="outline"
                disabled={range.start <= addDaysToDateOnly(today, -358)}
                onClick={() =>
                  setRange({
                    start: addDaysToDateOnly(range.start, -7),
                    end: addDaysToDateOnly(range.end, -7),
                  })
                }
              >
                {t("previous")}
              </Button>
              <Button
                variant="outline"
                disabled={addDaysToDateOnly(range.end, 7) > today}
                onClick={() =>
                  setRange({
                    start: addDaysToDateOnly(range.start, 7),
                    end: addDaysToDateOnly(range.end, 7),
                  })
                }
              >
                {t("next")}
              </Button>
            </div>
          )}
          <div className="max-w-xl">
            <ReportPeriodPicker
              mode={mode}
              value={range}
              onChange={setRange}
              minDate={addDaysToDateOnly(today, -365)}
              maxDate={today}
            />
          </div>
          <p className="mt-3 text-sm text-gray-600 dark:text-gray-300">
            {t("period", {
              start: formatDateOnly(range.start),
              end: formatDateOnly(range.end),
            })}
          </p>
        </ComponentCard>
        <WeeklyResult
          key={`${range.start}:${range.end}`}
          range={range}
          onReloadPeriods={reloadPeriods}
        />
      </div>
    </>
  );
}

function WeeklyResult({
  range,
  onReloadPeriods,
}: {
  range: ReportRange;
  onReloadPeriods: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "personalWeeklyReport" });
  const { start, end } = range;
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [version, setVersion] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    let timer: ReturnType<typeof setTimeout> | undefined;
    const load = async () => {
      try {
        const next = await getPersonalReport({ start, end }, controller.signal);
        if (controller.signal.aborted) return;
        setReport(next);
        setError(null);
        if (next.status === "running" || next.updating)
          timer = setTimeout(load, 10_000);
      } catch (failure) {
        if (controller.signal.aborted) return;
        if (
          failure instanceof ApiServiceError &&
          [401, 403].includes(failure.status)
        ) {
          setReport(null);
        }
        setError(
          t(
            failure instanceof ApiServiceError && failure.status === 403
              ? "forbidden"
              : "loadError",
          ),
        );
      } finally {
        if (!controller.signal.aborted) setLoading(false);
      }
    };
    void load();
    return () => {
      controller.abort();
      clearTimeout(timer);
    };
  }, [start, end, version, t]);
  return (
    <ComponentCard title={t("result")}>
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        <p
          role="status"
          className={`text-sm ${report?.status === "completed" ? "text-success-700 dark:text-success-300" : "text-gray-600 dark:text-gray-300"}`}
        >
          {loading ? t("loading") : report ? t(`status.${report.status}`) : ""}
        </p>
        <Button
          variant="outline"
          disabled={loading}
          onClick={() => {
            onReloadPeriods();
            setLoading(true);
            setVersion((value) => value + 1);
          }}
        >
          {t("reload")}
        </Button>
      </div>
      {error && (
        <p
          role="alert"
          className="mb-4 text-sm text-error-600 dark:text-error-400"
        >
          {error}
        </p>
      )}
      {report && (
        <div className="space-y-5">
          {(report.source_changed || report.updating) && (
            <p
              role="status"
              className="rounded-lg bg-warning-50 p-3 text-sm leading-6 text-warning-800 dark:bg-warning-950/40 dark:text-warning-200"
            >
              {t(report.updating ? "updating" : "sourceChanged")}
            </p>
          )}
          {report.is_mock && (
            <p className="text-sm text-warning-700 dark:text-warning-300">
              {t("mock")}
            </p>
          )}
          {report.captured_at && (
            <p className="text-xs text-gray-500 dark:text-gray-400">
              {t("captured", {
                time: new Intl.DateTimeFormat("vi-VN", {
                  timeZone: "Asia/Ho_Chi_Minh",
                  dateStyle: "short",
                  timeStyle: "short",
                }).format(new Date(report.captured_at)),
              })}
            </p>
          )}
          <ReportedSalesFigures
            totals={report.sales_metrics ?? report.employee?.sales_metrics}
            scope="personal"
          />
          <PersonalWeeklyReportContent report={report} />
        </div>
      )}
    </ComponentCard>
  );
}
