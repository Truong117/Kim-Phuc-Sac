import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import type { AutomationPageMeta } from "@/types/reportAutomation";

export default function AutomationPagination({
  meta,
  onPage,
  label,
}: {
  meta: AutomationPageMeta;
  onPage: (page: number) => void;
  label: string;
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportAutomation" });
  if (meta.total === 0) return null;
  return (
    <nav
      aria-label={label}
      className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4 text-xs text-gray-600 dark:border-gray-800 dark:text-gray-300"
    >
      <p aria-live="polite">
        {t("pageCount", {
          start: (meta.page - 1) * meta.per_page + 1,
          end: Math.min(meta.page * meta.per_page, meta.total),
          total: meta.total,
        })}
      </p>
      {meta.last_page > 1 ? (
        <div className="flex items-center gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={meta.page <= 1}
            onClick={() => onPage(meta.page - 1)}
          >
            {t("previous")}
          </Button>
          <span>{t("page", { page: meta.page, last: meta.last_page })}</span>
          <Button
            type="button"
            variant="outline"
            disabled={meta.page >= meta.last_page}
            onClick={() => onPage(meta.page + 1)}
          >
            {t("next")}
          </Button>
        </div>
      ) : null}
    </nav>
  );
}
