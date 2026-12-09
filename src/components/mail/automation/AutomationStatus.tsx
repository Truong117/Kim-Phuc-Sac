import { useTranslation } from "react-i18next";
import Badge from "@/components/ui/badge/Badge";

export default function AutomationStatus({
  category,
  status,
}: {
  category: "ai" | "mail" | "recipient";
  status: string;
}) {
  const { t } = useTranslation();
  const color = ["failed", "attention", "blocked"].includes(status)
    ? "error"
    : ["unknown", "expired", "cancelled", "skipped", "partial"].includes(status)
      ? "warning"
      : ["accepted", "completed"].includes(status)
        ? "success"
        : "light";
  return (
    <Badge color={color} size="sm">
      {t(`reportAutomation.statuses.${category}.${status}`, {
        defaultValue: t("reportAutomation.statuses.ai.unknown"),
      })}
    </Badge>
  );
}

export function AutomationReason({ code }: { code: string | null }) {
  const { t } = useTranslation();
  if (!code) return null;
  return (
    <p className="text-xs break-words text-gray-600 dark:text-gray-300">
      {t(`reportAutomation.reasons.${code}`, {
        defaultValue: t(`mailUi.errors.${code}`, {
          defaultValue: t(`reportMail.reason.${code}`, {
            defaultValue: t("reportAutomation.unknownReason"),
          }),
        }),
      })}{" "}
      <span className="break-all">({code})</span>
    </p>
  );
}
