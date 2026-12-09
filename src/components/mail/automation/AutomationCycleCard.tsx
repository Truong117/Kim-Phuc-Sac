import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import { formatDateOnly } from "@/utils/dateOnly";
import type {
  AutomationCounts,
  AutomationCycle,
} from "@/types/reportAutomation";
import AutomationStatus, { AutomationReason } from "./AutomationStatus";
import { automationTime } from "@/utils/reportAutomation";

export default function AutomationCycleCard({
  cycle,
  onRecipients,
}: {
  cycle: AutomationCycle;
  onRecipients: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportAutomation" });
  const counts = (value: AutomationCounts) =>
    value.total === 0 ? t("noRecipientsRecorded") : t("counts", { ...value });
  return (
    <article
      aria-label={t("cycleLabel", { id: cycle.id })}
      className="space-y-4 rounded-xl border border-gray-200 bg-white p-4 text-sm sm:p-5 dark:border-gray-700 dark:bg-gray-900"
    >
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h4 className="font-semibold text-gray-900 dark:text-white">
            {t(`kinds.${cycle.kind}`)} · {formatDateOnly(cycle.start_date)}
            {cycle.start_date === cycle.end_date
              ? ""
              : ` – ${formatDateOnly(cycle.end_date)}`}
          </h4>
          <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
            {t("cycleLabel", { id: cycle.id })}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <span>
            {t("ai")}:{" "}
            <AutomationStatus category="ai" status={cycle.ai_status} />
          </span>
          <span>
            {t("companyMail")}:{" "}
            <AutomationStatus category="mail" status={cycle.mail_status} />
          </span>
        </div>
      </div>
      <dl className="grid gap-x-5 gap-y-3 text-xs text-gray-700 sm:grid-cols-2 dark:text-gray-300">
        {[
          ["actor", cycle.actor.name || t("accountId", { id: cycle.actor.id })],
          ["scheduledAt", automationTime(cycle.mail_due_at)],
          ["expiresAt", automationTime(cycle.expires_at)],
          ["updatedAt", automationTime(cycle.updated_at)],
        ].map(([label, value]) => (
          <div key={label}>
            <dt className="text-gray-500 dark:text-gray-400">{t(label)}</dt>
            <dd className="mt-1 break-words">{value}</dd>
          </div>
        ))}
      </dl>
      <p className="rounded-lg bg-gray-50 p-3 text-xs leading-6 text-gray-700 dark:bg-gray-800 dark:text-gray-300">
        {t(`mailHints.${cycle.mail_status}`)}
      </p>
      <div className="space-y-2 text-xs text-gray-700 dark:text-gray-300">
        <p>
          <strong>{t("companyMail")}: </strong>
          {counts(cycle.company)}
        </p>
        {cycle.personal ? (
          <p>
            <strong>{t("personalMail")}: </strong>
            {counts(cycle.personal)}
          </p>
        ) : null}
      </div>
      {cycle.error_code ? (
        <div className="space-y-1">
          <p className="text-xs text-gray-500 dark:text-gray-400">
            {t("lastCycleNotice")}
          </p>
          <AutomationReason code={cycle.error_code} />
        </div>
      ) : null}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <details className="text-xs text-gray-600 dark:text-gray-300">
          <summary className="cursor-pointer rounded font-medium text-kps-primary focus-visible:outline-2 focus-visible:outline-kps-primary dark:text-brand-300">
            {t("processingDetails")}
          </summary>
          <dl className="mt-2 space-y-1">
            {[
              ["aiDueAt", automationTime(cycle.due_at)],
              ["sourceClosesAt", automationTime(cycle.source_closes_at)],
              [
                "nextCheckAt",
                cycle.finalized_at
                  ? t("finalized")
                  : automationTime(cycle.next_check_at),
              ],
              [
                "analysisId",
                cycle.analysis_id === null ? "—" : String(cycle.analysis_id),
              ],
              [
                "mailAnalysisId",
                cycle.mail_analysis_id === null
                  ? "—"
                  : String(cycle.mail_analysis_id),
              ],
              ["mailFrozenAt", automationTime(cycle.mail_frozen_at)],
            ].map(([label, value]) => (
              <div key={label}>
                <dt className="inline">{t(label)}: </dt>
                <dd className="inline">{value}</dd>
              </div>
            ))}
          </dl>
        </details>
        <Button type="button" variant="outline" onClick={onRecipients}>
          {t("viewRecipients")}
        </Button>
      </div>
    </article>
  );
}
