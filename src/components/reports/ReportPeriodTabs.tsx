import { useTranslation } from "react-i18next";
import type { ReportMode } from "@/utils/reportPeriod";

export default function ReportPeriodTabs({
  mode,
  onChange,
  disabled = false,
}: {
  mode: ReportMode;
  onChange: (mode: ReportMode) => void;
  disabled?: boolean;
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportPeriod" });
  return (
    <nav
      aria-label={t("tabs")}
      className="mb-5 flex gap-6 border-b border-gray-200 dark:border-gray-700"
    >
      {(["day", "week", "month"] as const).map((value) => (
        <button
          key={value}
          type="button"
          disabled={disabled}
          aria-current={value === mode ? "page" : undefined}
          onClick={() => onChange(value)}
          className={`min-h-11 border-b-2 px-2 py-3 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-kps-primary disabled:opacity-50 ${value === mode ? "border-kps-primary text-kps-primary dark:border-sidebar-selected dark:text-sidebar-selected" : "border-transparent text-gray-500 hover:text-kps-primary dark:text-gray-400 dark:hover:text-sidebar-selected"}`}
        >
          {t(value)}
        </button>
      ))}
    </nav>
  );
}
