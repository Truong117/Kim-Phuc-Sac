import Button from "@/components/ui/button/Button";
import { ChevronDownIcon, UserCircleIcon } from "@/icons";
import type { WebsiteLeadListResponse } from "@/types/websiteLeads";
import { formatLeadTime } from "@/utils/websiteLeads";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import { LeadMailStatus, LeadStatusBadge } from "./LeadStatusBadge";

type Props = {
  response?: WebsiteLeadListResponse | null;
  selectedId?: number;
  manager: boolean;
  loading: boolean;
  onRefresh: () => void;
  onPage: (page: number) => void;
  onClear?: () => void;
};

export default function LeadList({
  response,
  selectedId,
  manager,
  loading,
  onRefresh,
  onPage,
  onClear,
}: Props) {
  const { t } = useTranslation("common", { keyPrefix: "websiteLeads" });
  const meta = response?.meta;
  const offset = meta ? (meta.current_page - 1) * meta.per_page : 0;
  return (
    <section
      aria-label={t("listTitle")}
      aria-busy={loading}
      className="min-w-0 rounded-2xl border border-gray-200 bg-white text-sm text-gray-800 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-200"
    >
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 p-4 sm:px-5 dark:border-gray-800">
        <div>
          <h3 className="text-base font-semibold">{t("listTitle")}</h3>
          {meta && (
            <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
              {t("total", { count: meta.total })} ·{" "}
              {t(manager ? "scopeAll" : "scopeMine")}
            </p>
          )}
        </div>
        <button
          type="button"
          disabled={loading}
          onClick={onRefresh}
          className="min-h-10 text-xs font-medium text-kps-primary hover:underline disabled:opacity-50 dark:text-brand-200"
        >
          {t("refresh")}
        </button>
      </div>
      {response === null ? (
        <p role="alert" className="p-5 text-error-600 dark:text-error-400">
          {t("loadError")}
        </p>
      ) : !response ? (
        <p className="p-5 text-gray-600 dark:text-gray-400">{t("loading")}</p>
      ) : !response.data.length ? (
        <div className="space-y-3 p-5">
          <p>{t(onClear ? "noMatch" : "emptyTitle")}</p>
          {onClear ? (
            <Button size="sm" variant="outline" onClick={onClear}>
              {t("clearFilters")}
            </Button>
          ) : (
            !manager && (
              <p className="text-gray-600 dark:text-gray-400">
                {t("emptyDescription")}
              </p>
            )
          )}
        </div>
      ) : (
        <ul className="divide-y divide-gray-100 p-2 dark:divide-gray-800">
          {response.data.map((lead) => (
            <li key={lead.id}>
              <Link
                to={"/website-leads/" + lead.id}
                aria-label={t("openLead", { code: lead.code, name: lead.name })}
                aria-current={lead.id === selectedId ? "page" : undefined}
                className="block space-y-1.5 rounded-lg border-s-3 border-transparent p-3 wrap-anywhere hover:bg-gray-50 aria-[current=page]:border-kps-primary aria-[current=page]:bg-kps-primary/10 dark:hover:bg-gray-800 dark:aria-[current=page]:bg-brand-300/10"
              >
                <div className="flex flex-wrap items-center justify-between gap-1">
                  <span className="font-semibold">
                    {lead.is_test && (
                      <span className="me-1 text-xs text-warning-700 dark:text-warning-400">
                        [{t("test")}]
                      </span>
                    )}
                    {lead.name}
                  </span>
                  <LeadStatusBadge status={lead.status} />
                </div>
                <p className="text-xs text-gray-600 dark:text-gray-400">
                  {lead.product_name}
                </p>
                <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs text-gray-500 dark:text-gray-400">
                  <time dateTime={lead.submitted_at || lead.created_at}>
                    {formatLeadTime(lead.submitted_at || lead.created_at)}
                  </time>
                  {manager && (
                    <span
                      className={
                        "inline-flex items-center gap-1 " +
                        (!lead.assignee
                          ? "text-kps-primary dark:text-brand-200"
                          : "")
                      }
                    >
                      <UserCircleIcon
                        aria-hidden="true"
                        className="size-4 shrink-0"
                      />
                      {lead.assignee?.name || t("withoutOwner")}
                    </span>
                  )}
                  {[
                    "failed",
                    "unknown",
                    "blocked",
                    "reconnect_required",
                    "configuration_error",
                  ].includes(lead.mail_status.toLowerCase()) && (
                    <LeadMailStatus status={lead.mail_status} />
                  )}
                </div>
              </Link>
            </li>
          ))}
        </ul>
      )}
      {meta && meta.total > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 px-4 py-3 text-xs text-gray-600 dark:border-gray-800 dark:text-gray-400">
          {t("range", {
            start: offset + 1,
            end: Math.min(offset + meta.per_page, meta.total),
            total: meta.total,
          })}
          <div className="flex gap-1.5">
            {([-1, 1] as const).map((direction) => (
              <button
                key={direction}
                type="button"
                aria-label={t(direction < 0 ? "previous" : "next")}
                className="grid size-9 place-items-center rounded-lg border border-gray-200 hover:bg-gray-50 disabled:cursor-default disabled:opacity-40 dark:border-gray-700 dark:hover:bg-gray-800"
                disabled={
                  loading ||
                  (direction < 0
                    ? meta.current_page <= 1
                    : meta.current_page >= meta.last_page)
                }
                onClick={() => onPage(meta.current_page + direction)}
              >
                <ChevronDownIcon
                  aria-hidden="true"
                  className={
                    direction < 0 ? "size-4 rotate-90" : "size-4 -rotate-90"
                  }
                />
              </button>
            ))}
          </div>
        </div>
      )}
    </section>
  );
}
