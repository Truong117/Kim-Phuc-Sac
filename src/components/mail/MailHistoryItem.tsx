import { useTranslation } from "react-i18next";
import type { MailHistoryEntry } from "@/services/mailService";
import Button from "@/components/ui/button/Button";
import Badge from "@/components/ui/badge/Badge";
import MailMessageStatus from "./MailMessageStatus";

const timeFormatter = new Intl.DateTimeFormat("vi-VN", {
  dateStyle: "short",
  timeStyle: "short",
  timeZone: "Asia/Ho_Chi_Minh",
});
const dateFormatter = new Intl.DateTimeFormat("vi-VN", {
  dateStyle: "short",
  timeZone: "Asia/Ho_Chi_Minh",
});

export default function MailHistoryItem({
  entry,
  actorId,
  onReuse,
  reuseDisabled,
}: {
  entry: MailHistoryEntry;
  actorId?: string;
  onReuse?: (id: string) => void;
  reuseDisabled?: boolean;
}) {
  const { t } = useTranslation();
  const audit = entry.audit;
  const time = (value: string | null) => {
    const date = value ? new Date(value) : null;
    return date && Number.isFinite(date.getTime())
      ? timeFormatter.format(date)
      : t("mailUi.audit.noInformation");
  };
  const date = (value: string) => {
    const parsed = new Date(`${value}T00:00:00+07:00`);
    return Number.isFinite(parsed.getTime())
      ? dateFormatter.format(parsed)
      : t("mailUi.audit.noInformation");
  };
  const errorText = entry.error_code
    ? t(`mailUi.errors.${entry.error_code}`, {
        defaultValue: t(`reportMail.reason.${entry.error_code}`, {
          defaultValue: t("mailUi.deliveryError"),
        }),
      })
    : null;

  return (
    <li className="space-y-3 py-4 text-sm">
      <div className="flex flex-col items-start justify-between gap-3 sm:flex-row">
        <div className="min-w-0 flex-1 space-y-1">
          <p className="font-medium break-words text-gray-900 dark:text-white">
            {entry.subject || t("mailUi.audit.untitled")}
          </p>
          <p className="break-all text-gray-700 dark:text-gray-300">
            {audit?.recipient_name ? `${audit.recipient_name} · ` : ""}
            {entry.recipient_email}
          </p>
          {audit ? (
            <div className="flex flex-wrap items-center gap-2 pt-1">
              <Badge
                color={audit.source === "automatic" ? "primary" : "light"}
                size="sm"
              >
                {t(`mailUi.audit.sources.${audit.source}`, {
                  defaultValue: t("mailUi.audit.sources.unknown"),
                })}
              </Badge>
              <span className="text-xs text-gray-500 dark:text-gray-400">
                {t(`mailUi.audit.details.${audit.source_detail}`, {
                  defaultValue: t("mailUi.audit.noInformation"),
                })}
              </span>
            </div>
          ) : null}
        </div>
        <div className="self-end sm:self-auto">
          <MailMessageStatus status={entry.status} />
        </div>
      </div>
      {audit ? (
        <dl className="grid gap-x-6 gap-y-2 text-xs text-gray-700 sm:grid-cols-2 dark:text-gray-300">
          <div>
            <dt className="text-gray-500 dark:text-gray-400">
              {t(`mailUi.audit.actorLabels.${audit.source}`, {
                defaultValue: t("mailUi.audit.actorLabels.unknown"),
              })}
            </dt>
            <dd className="mt-0.5 break-words">
              {audit.created_by_name ||
                t("mailUi.audit.accountId", { id: entry.created_by })}
            </dd>
          </div>
          <div>
            <dt className="text-gray-500 dark:text-gray-400">
              {t("mailUi.audit.period")}
            </dt>
            <dd className="mt-0.5">
              {audit.period
                ? `${t(`mailUi.audit.periodKinds.${audit.period.kind}`)} · ${date(audit.period.start_date)}${audit.period.start_date === audit.period.end_date ? "" : ` – ${date(audit.period.end_date)}`}`
                : t("mailUi.audit.noLinkedPeriod")}
            </dd>
          </div>
          <div>
            <dt className="text-gray-500 dark:text-gray-400">
              {t("mailUi.audit.createdAt")}
            </dt>
            <dd className="mt-0.5">{time(entry.created_at)}</dd>
          </div>
          {audit.scheduled_at ? (
            <div>
              <dt className="text-gray-500 dark:text-gray-400">
                {t("mailUi.audit.scheduledAt")}
              </dt>
              <dd className="mt-0.5">{time(audit.scheduled_at)}</dd>
            </div>
          ) : null}
          {entry.accepted_at ? (
            <div>
              <dt className="text-gray-500 dark:text-gray-400">
                {t("mailUi.audit.acceptedAt")}
              </dt>
              <dd className="mt-0.5">{time(entry.accepted_at)}</dd>
            </div>
          ) : null}
        </dl>
      ) : (
        <p className="text-xs text-gray-500 dark:text-gray-400">
          {time(entry.created_at)}
        </p>
      )}
      {errorText ? (
        <p className="text-xs break-words text-error-600 dark:text-error-400">
          {t("mailUi.audit.reason")}: {errorText}{" "}
          <span>({entry.error_code})</span>
        </p>
      ) : null}
      <div className="flex flex-wrap items-start justify-between gap-3">
        {audit ? (
          <details className="min-w-0 text-xs text-gray-500 dark:text-gray-400">
            <summary className="cursor-pointer rounded text-kps-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-kps-primary dark:text-brand-400">
              {t("mailUi.audit.technicalDetails")}
            </summary>
            <dl className="mt-2 space-y-1 break-all">
              <div>
                <dt className="inline">{t("mailUi.audit.requestId")}: </dt>
                <dd className="inline">{entry.id}</dd>
              </div>
              <div>
                <dt className="inline">{t("mailUi.audit.attempts")}: </dt>
                <dd className="inline">{audit.attempts}</dd>
              </div>
              {audit.started_at ? (
                <div>
                  <dt className="inline">{t("mailUi.audit.startedAt")}: </dt>
                  <dd className="inline">{time(audit.started_at)}</dd>
                </div>
              ) : null}
              {audit.expires_at ? (
                <div>
                  <dt className="inline">{t("mailUi.audit.expiresAt")}: </dt>
                  <dd className="inline">{time(audit.expires_at)}</dd>
                </div>
              ) : null}
              <div>
                <dt className="inline">{t("mailUi.audit.updatedAt")}: </dt>
                <dd className="inline">{time(audit.updated_at)}</dd>
              </div>
            </dl>
          </details>
        ) : null}
        {onReuse &&
        entry.kind === "internal" &&
        entry.created_by === actorId ? (
          <Button
            type="button"
            variant="outline"
            disabled={reuseDisabled}
            onClick={() => onReuse(entry.id)}
          >
            {t("mailFlow.reuse")}
          </Button>
        ) : null}
      </div>
    </li>
  );
}
