import { useId } from "react";
import { Link } from "react-router";
import { useTranslation } from "react-i18next";
import { formatDateOnly } from "@/utils/dateOnly";
import { formatReportedSalesValue } from "@/utils/reportSales";
import type { ReportedSalesTotals } from "@/types/reportedSales";

export default function ReportedSalesFigures({
  totals,
  scope = "employee",
}: {
  totals?: ReportedSalesTotals;
  scope?: "company" | "personal" | "employee";
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportedSales" });
  const id = useId();
  if (!totals) return null;
  return (
    <section
      aria-labelledby={id}
      className="space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"
    >
      <div>
        <h3 id={id} className="font-semibold text-gray-900 dark:text-white">
          {t(`${scope}Title`)}
        </h3>
        <p className="mt-2 text-theme-xs leading-6 text-gray-500 dark:text-gray-400">
          {t("basis", { count: totals.report_count })}
        </p>
      </div>
      <dl className="grid gap-4 sm:grid-cols-2">
        {(["revenue", "quantity"] as const).map((key) => {
          const metric = totals[key];
          const value =
            metric.status === "confirmed"
              ? formatReportedSalesValue(metric.value)
              : null;
          return (
            <div
              key={key}
              className="min-w-0 rounded-lg bg-kps-primary/5 p-3 dark:bg-kps-primary/15"
            >
              <dt className="text-sm text-gray-600 dark:text-gray-300">
                {t(key)}
              </dt>
              <dd className="mt-2 text-lg font-semibold break-words text-gray-900 dark:text-white">
                {value === null
                  ? t(
                      `status.${metric.status === "confirmed" ? "needs_confirmation" : metric.status}`,
                    )
                  : `${value} ${key === "revenue" ? t("vnd") : (metric.unit ?? "")}`}
              </dd>
              <dd>
                <p className="mt-2 text-theme-xs text-gray-500 dark:text-gray-400">
                  {t("coverage", {
                    count: metric.source_report_count,
                    total: totals.report_count,
                  })}
                </p>
                {key === "quantity" &&
                  metric.status !== "confirmed" &&
                  metric.breakdown.length > 0 && (
                    <div className="mt-3 text-sm leading-6 text-gray-700 dark:text-gray-300">
                      <p className="font-medium">{t("byUnit")}</p>
                      <ul>
                        {metric.breakdown.map((row) => (
                          <li key={row.unit}>
                            {formatReportedSalesValue(row.value)} {row.unit}
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}
                {metric.issues.length > 0 && (
                  <details className="mt-3 text-sm leading-6 text-warning-800 dark:text-warning-200">
                    <summary className="cursor-pointer font-medium">
                      {t("review", { count: metric.issues.length })}
                    </summary>
                    <ul className="mt-2 space-y-3">
                      {metric.issues.map((issue, index) => (
                        <li
                          key={`${issue.report_id}:${issue.item_id}:${issue.reason}:${index}`}
                        >
                          <p>{t(`reasons.${issue.reason}`)}</p>
                          <Link
                            to={`/reports/${issue.report_id}#work-item-${issue.item_id}`}
                            className="text-kps-primary underline dark:text-sidebar-selected"
                          >
                            {t("source", {
                              id: issue.report_id,
                              date: formatDateOnly(issue.date),
                            })}
                          </Link>
                          <p className="text-theme-xs break-words whitespace-pre-wrap text-gray-600 dark:text-gray-300">
                            {issue.quote}
                          </p>
                        </li>
                      ))}
                    </ul>
                  </details>
                )}
              </dd>
            </div>
          );
        })}
      </dl>
      <p className="text-theme-xs leading-6 text-gray-500 dark:text-gray-400">
        {t("unknown")}
      </p>
    </section>
  );
}
