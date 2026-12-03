import { Link } from "react-router";
import { useTranslation } from "react-i18next";
import { formatDateOnly } from "@/utils/dateOnly";
import type { AnalysisSource, WorkTotal } from "@/types/workReportAnalysis";

export default function WorkAnalysisQuantityReview({
  totals,
  sources,
}: {
  totals: WorkTotal[];
  sources: AnalysisSource[];
}) {
  const { t } = useTranslation("common", { keyPrefix: "workReportAnalysis" });
  return (
    <ul className="space-y-3">
      {totals.map((total, index) => {
        const cumulative = total.entries.some(
          (entry) => entry.basis === "cumulative",
        );
        const unclear = total.entries.some(
          (entry) => entry.basis === "unclear",
        );
        const refs = total.entries.filter(
          (entry, entryIndex, entries) =>
            entries.findIndex(
              (other) =>
                other.report_id === entry.report_id &&
                other.item_id === entry.item_id,
            ) === entryIndex,
        );
        return (
          <li
            key={`${total.metric}:${total.unit}:${index}`}
            className="space-y-1"
          >
            <p className="font-medium break-words">
              {total.metric}
              {total.unit ? ` (${total.unit})` : ""}
            </p>
            <p className="text-xs leading-6">
              {t(
                `weeklyWork.reviewReason.${cumulative ? "cumulative" : unclear ? "unclear" : "overlap"}`,
              )}
            </p>
            {refs.length > 0 && (
              <details className="text-xs leading-6">
                <summary className="cursor-pointer underline">
                  {t("weeklyWork.quantitySources")}
                </summary>
                <ul className="mt-1 space-y-1">
                  {refs.map((entry) => {
                    const source = sources.find(
                      (candidate) => candidate.id === entry.report_id,
                    );
                    return (
                      <li key={`${entry.report_id}:${entry.item_id}`}>
                        <Link
                          to={`/reports/${entry.report_id}#work-item-${entry.item_id}`}
                          className="break-words text-brand-700 underline dark:text-brand-300"
                        >
                          {t("weeklyWork.source", {
                            report: entry.report_id,
                            item: entry.item_id,
                          })}
                          {source ? ` · ${formatDateOnly(source.date)}` : ""}
                        </Link>
                      </li>
                    );
                  })}
                </ul>
              </details>
            )}
          </li>
        );
      })}
    </ul>
  );
}
