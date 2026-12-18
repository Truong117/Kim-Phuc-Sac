import Badge from "@/components/ui/badge/Badge";
import { CheckCircleIcon } from "@/icons";
import type { WebsiteLeadStatus } from "@/types/websiteLeads";
import { useTranslation } from "react-i18next";

export function LeadStatusBadge({ status }: { status: WebsiteLeadStatus }) {
  const { t } = useTranslation();
  const color =
    status === "COMPLETED"
      ? "success"
      : status === "IN_PROGRESS"
        ? "info"
        : status === "NO_INTEREST"
          ? "light"
          : "primary";
  return (
    <Badge
      color={color}
      size="sm"
      startIcon={
        <span
          className="block size-1.5 rounded-full bg-current"
          aria-hidden="true"
        />
      }
    >
      {t(`websiteLeads.status.${status}`)}
    </Badge>
  );
}

export function LeadMailStatus({ status }: { status: string }) {
  const { t } = useTranslation();
  const value = status.toLowerCase();
  const key =
    value === "waiting_assignment"
      ? "waiting_assignment"
      : value === "cancelled"
        ? "cancelled"
        : ["sent", "accepted"].includes(value)
          ? "accepted"
          : value === "unknown"
            ? "unknown"
            : [
                  "failed",
                  "blocked",
                  "reconnect_required",
                  "configuration_error",
                ].includes(value)
              ? "failed"
              : "queued";
  if (key === "accepted") {
    return (
      <span className="inline-flex items-center gap-1 text-success-700 dark:text-success-400">
        <CheckCircleIcon className="size-4" aria-hidden="true" />
        {t("websiteLeads.mail.accepted")}
      </span>
    );
  }
  return (
    <Badge color={key === "queued" ? "light" : "warning"} size="sm">
      {t(`websiteLeads.mail.${key}`)}
    </Badge>
  );
}
