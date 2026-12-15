import Badge from "@/components/ui/badge/Badge";
import type { WebsiteLeadStatus } from "@/types/websiteLeads";
import { useTranslation } from "react-i18next";

export function LeadStatusBadge({ status }: { status: WebsiteLeadStatus }) {
  const { t } = useTranslation();
  const color =
    status === "COMPLETED"
      ? "success"
      : status === "IN_PROGRESS"
        ? "info"
        : "warning";
  return (
    <Badge color={color} size="sm">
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
  return (
    <Badge
      color={
        key === "accepted" ? "success" : key === "queued" ? "light" : "warning"
      }
      size="sm"
    >
      {t(`websiteLeads.mail.${key}`)}
    </Badge>
  );
}
