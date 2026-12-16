import Badge from "@/components/ui/badge/Badge";
import Button from "@/components/ui/button/Button";
import { getWebsiteLeads } from "@/services/websiteLeadService";
import type { WebsiteLeadListResponse } from "@/types/websiteLeads";
import { formatLeadTime } from "@/utils/websiteLeads";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import { LeadMailStatus, LeadStatusBadge } from "./LeadStatusBadge";

export default function LeadList() {
  const { t } = useTranslation();
  const [page, setPage] = useState(1);
  const [version, setVersion] = useState(0);
  const [response, setResponse] = useState<WebsiteLeadListResponse | null>(
    null,
  );
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    void getWebsiteLeads(page, controller.signal)
      .then(setResponse)
      .catch(() => {
        if (!controller.signal.aborted) setError(true);
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
    return () => controller.abort();
  }, [page, version]);

  const refresh = () => {
    setLoading(true);
    setError(false);
    setVersion((value) => value + 1);
  };
  const changePage = (next: number) => {
    setLoading(true);
    setError(false);
    setPage(next);
  };

  return (
    <section aria-label={t("websiteLeads.listTitle")} className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-gray-600 dark:text-gray-400">
          {t("websiteLeads.total", { count: response?.meta.total ?? 0 })}
        </p>
        <Button
          variant="outline"
          size="sm"
          disabled={loading}
          onClick={refresh}
        >
          {t("websiteLeads.refresh")}
        </Button>
      </div>
      {loading ? (
        <p
          role="status"
          className="py-10 text-center text-gray-500 dark:text-gray-400"
        >
          {t("websiteLeads.loading")}
        </p>
      ) : error ? (
        <p
          role="alert"
          className="rounded-xl border border-error-200 bg-error-50 p-5 text-sm text-error-700 dark:border-error-800 dark:bg-error-500/10 dark:text-error-400"
        >
          {t("websiteLeads.loadError")}
        </p>
      ) : response?.data.length ? (
        <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
          {response.data.map((lead) => (
            <article
              key={lead.id}
              className="flex min-w-0 flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <Link
                  to={`/website-leads/${lead.id}`}
                  className="rounded text-sm font-semibold text-brand-600 hover:underline focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-400"
                >
                  {lead.code}
                </Link>
                <div className="flex items-center gap-2">
                  {lead.is_test && (
                    <Badge size="sm" color="light">
                      {t("websiteLeads.test")}
                    </Badge>
                  )}
                  <LeadStatusBadge status={lead.status} />
                </div>
              </div>
              <div className="min-w-0">
                <h2 className="text-lg font-semibold break-words text-gray-900 dark:text-gray-100">
                  {lead.name}
                </h2>
                <a
                  href={`tel:${lead.phone.replace(/[^+0-9]/g, "")}`}
                  className="mt-1 inline-block rounded text-sm text-brand-600 hover:underline dark:text-brand-400"
                >
                  {lead.phone}
                </a>
                <p className="mt-3 text-sm leading-6 break-words text-gray-600 dark:text-gray-400">
                  {lead.product_name}
                </p>
              </div>
              <dl className="mt-auto space-y-2 border-t border-gray-100 pt-4 text-sm dark:border-gray-800">
                <div className="flex justify-between gap-4">
                  <dt className="text-gray-500 dark:text-gray-400">
                    {t("websiteLeads.receivedAt")}
                  </dt>
                  <dd className="text-end text-gray-800 dark:text-gray-200">
                    {formatLeadTime(lead.submitted_at ?? lead.created_at)}
                  </dd>
                </div>
                <div className="flex justify-between gap-4">
                  <dt className="text-gray-500 dark:text-gray-400">
                    {t("websiteLeads.assignee")}
                  </dt>
                  <dd className="text-end break-words text-gray-800 dark:text-gray-200">
                    {lead.assignee?.name ?? t("websiteLeads.unassigned")}
                  </dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                  <dt className="text-gray-500 dark:text-gray-400">
                    {t("websiteLeads.email")}
                  </dt>
                  <dd>
                    <LeadMailStatus status={lead.mail_status} />
                  </dd>
                </div>
              </dl>
              <Link
                to={`/website-leads/${lead.id}`}
                className="rounded-lg bg-gray-50 px-4 py-3 text-center text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-brand-500 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
              >
                {t("websiteLeads.open")}
              </Link>
            </article>
          ))}
        </div>
      ) : (
        <div className="rounded-2xl border border-dashed border-gray-300 bg-white px-5 py-14 text-center dark:border-gray-700 dark:bg-gray-900">
          <h2 className="font-semibold text-gray-900 dark:text-gray-100">
            {t("websiteLeads.emptyTitle")}
          </h2>
          <p className="mx-auto mt-2 max-w-lg text-sm leading-6 text-gray-500 dark:text-gray-400">
            {t("websiteLeads.emptyDescription")}
          </p>
        </div>
      )}
      {response && !error && (
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-sm text-gray-500 dark:text-gray-400">
            {t("websiteLeads.page", {
              current: response.meta.current_page,
              total: response.meta.last_page,
            })}
          </p>
          <div className="flex gap-2">
            <Button
              size="sm"
              variant="outline"
              disabled={loading || page <= 1}
              onClick={() => changePage(page - 1)}
            >
              {t("websiteLeads.previous")}
            </Button>
            <Button
              size="sm"
              variant="outline"
              disabled={loading || page >= response.meta.last_page}
              onClick={() => changePage(page + 1)}
            >
              {t("websiteLeads.next")}
            </Button>
          </div>
        </div>
      )}
    </section>
  );
}
