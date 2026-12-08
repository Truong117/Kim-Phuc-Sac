import { useState } from "react";
import { useTranslation } from "react-i18next";
import type { MailHistoryEntry } from "@/services/mailService";
import Button from "@/components/ui/button/Button";
import ComponentCard from "@/components/common/ComponentCard";
import MailHistoryItem from "./MailHistoryItem";

const PAGE_SIZE = 5;

export default function MailHistory({
  entries,
  title,
  desc,
  actorId,
  onReuse,
  reuseDisabled,
}: {
  entries: MailHistoryEntry[];
  title?: string;
  desc?: string;
  actorId?: string;
  onReuse?: (id: string) => void;
  reuseDisabled?: boolean;
}) {
  const { t } = useTranslation();
  const [page, setPage] = useState(1);
  const pages = Math.max(1, Math.ceil(entries.length / PAGE_SIZE));
  const currentPage = Math.min(page, pages);
  const start = (currentPage - 1) * PAGE_SIZE;
  return (
    <ComponentCard
      className="kps-ai-theme"
      title={title || t("mailUi.historyTitle")}
      desc={desc || t("mailUi.historyDescription")}
    >
      {entries.length === 0 ? (
        <p className="text-sm text-gray-500 dark:text-gray-400">
          {t("mailUi.emptyHistory")}
        </p>
      ) : (
        <>
          {entries.some((entry) => entry.audit) ? (
            <p className="text-xs text-gray-500 dark:text-gray-400">
              {t("mailUi.audit.attributionNote")}
            </p>
          ) : null}
          <div
            role="region"
            aria-label={t("mailUi.audit.list")}
            tabIndex={0}
            className="custom-scrollbar max-h-128 overflow-y-auto rounded-lg pe-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-kps-primary"
          >
            <ul className="divide-y divide-gray-200 dark:divide-gray-800">
              {entries.slice(start, start + PAGE_SIZE).map((entry) => (
                <MailHistoryItem
                  key={entry.id}
                  entry={entry}
                  actorId={actorId}
                  onReuse={onReuse}
                  reuseDisabled={reuseDisabled}
                />
              ))}
            </ul>
          </div>
          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-3 dark:border-gray-800">
            <p
              className="text-xs text-gray-500 dark:text-gray-400"
              aria-live="polite"
            >
              {t("mailUi.audit.pageCount", {
                start: start + 1,
                end: Math.min(start + PAGE_SIZE, entries.length),
                total: entries.length,
              })}
            </p>
            {pages > 1 ? (
              <nav
                aria-label={t("mailUi.audit.pagination")}
                className="flex items-center gap-2"
              >
                <Button
                  type="button"
                  variant="outline"
                  disabled={currentPage === 1}
                  onClick={() => setPage(currentPage - 1)}
                >
                  {t("mailUi.audit.previous")}
                </Button>
                <span className="text-xs text-gray-500 dark:text-gray-400">
                  {currentPage}/{pages}
                </span>
                <Button
                  type="button"
                  variant="outline"
                  disabled={currentPage === pages}
                  onClick={() => setPage(currentPage + 1)}
                >
                  {t("mailUi.audit.next")}
                </Button>
              </nav>
            ) : null}
          </div>
        </>
      )}
    </ComponentCard>
  );
}
