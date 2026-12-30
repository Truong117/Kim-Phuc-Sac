import { useTranslation } from "react-i18next";
import type { FacebookAnalyticsData } from "@/types/facebookAnalytics";
import { observationDate } from "@/utils/facebookAnalytics";

// Only known categories may reach the translation layer, never provider text.
function reasonKey(code?: string | null) {
  switch (code) {
    case "SOCIAL_RATE_LIMITED":
      return "rate";
    case "SOCIAL_RECONNECT_REQUIRED":
      return "connection";
    case "SOCIAL_PERMISSION_OR_OBJECT_UNAVAILABLE":
      return "permission";
    case "SOCIAL_PROVIDER_UNAVAILABLE":
      return "provider";
    case "FACEBOOK_ANALYTICS_ACCESS_CHANGED":
      return "access";
    case "FACEBOOK_ANALYTICS_CATALOGUE_LIMIT":
    case "FACEBOOK_ANALYTICS_SYNC_LIMIT":
      return "limit";
    case "FACEBOOK_ANALYTICS_CURSOR_STALLED":
      return "cursor";
    case "FACEBOOK_ANALYTICS_JOB_FAILED":
      return "worker";
    case "FACEBOOK_ANALYTICS_SCHEDULE_DISABLED":
      return "disabled";
    default:
      return "unknown";
  }
}

interface Props {
  data: FacebookAnalyticsData;
  cooldown: string | null;
}

export default function AnalyticsSyncNotice({ data, cooldown }: Props) {
  const { t } = useTranslation("common", { keyPrefix: "facebookAnalytics" });
  const plan = data.sampling;
  const paused = plan?.enabled && plan.status === "paused";
  const code = plan?.error_code ?? data.sync.error_code;
  if (!paused && !code) return null;
  const attempts = plan?.recovery_attempts ?? 0;
  const limit = plan?.recovery_limit ?? 0;

  return (
    <div
      role="status"
      className="space-y-1 rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-500/20 dark:bg-warning-500/10 dark:text-warning-300"
    >
      <p className="font-medium">
        {paused
          ? plan.failures
            ? t("recovery.failures", { count: plan.failures })
            : t("recovery.paused")
          : t("syncFailed")}{" "}
        {t(`recovery.reasons.${reasonKey(code)}`)}
      </p>
      {paused && plan.recovery_at && (
        <p>
          {t("recovery.auto", { at: observationDate(plan.recovery_at) })}{" "}
          {limit > 0 && t("recovery.attempts", { count: attempts, limit })}
        </p>
      )}
      {paused && !plan.recovery_at && limit > 0 && attempts >= limit && (
        <p>{t("recovery.exhausted", { limit })}</p>
      )}
      {cooldown && (
        <p>{t("recovery.cooldown", { at: observationDate(cooldown) })}</p>
      )}
    </div>
  );
}
