import ComponentCard from "@/components/common/ComponentCard";
import Badge from "@/components/ui/badge/Badge";
import Button from "@/components/ui/button/Button";
import { ApiServiceError } from "@/services/apiClient";
import { getWebsiteLead } from "@/services/websiteLeadService";
import type { WebsiteLead } from "@/types/websiteLeads";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import LeadCareForm from "./LeadCareForm";
import { formatLeadTime } from "@/utils/websiteLeads";
import { LeadMailStatus, LeadStatusBadge } from "./LeadStatusBadge";

export default function LeadDetail({
  id,
  editable,
}: {
  id: number;
  editable: boolean;
}) {
  const { t } = useTranslation();
  const [lead, setLead] = useState<WebsiteLead | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<"notFound" | "loadError" | null>(null);
  const [version, setVersion] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    void getWebsiteLead(id, controller.signal)
      .then(setLead)
      .catch((reason: unknown) => {
        if (!controller.signal.aborted)
          setError(
            reason instanceof ApiServiceError &&
              [403, 404].includes(reason.status)
              ? "notFound"
              : "loadError",
          );
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
    return () => controller.abort();
  }, [id, version]);

  return (
    <div className="space-y-5">
      <Link
        to="/website-leads"
        className="inline-block rounded text-sm font-semibold text-brand-600 hover:underline dark:text-brand-400"
      >
        {t("websiteLeads.back")}
      </Link>
      {loading ? (
        <p
          role="status"
          className="py-10 text-center text-gray-500 dark:text-gray-400"
        >
          {t("websiteLeads.loading")}
        </p>
      ) : error ? (
        <div className="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
          <p role="alert" className="text-sm text-gray-700 dark:text-gray-300">
            {t(`websiteLeads.${error}`)}
          </p>
          {error === "loadError" && (
            <Button
              variant="outline"
              onClick={() => {
                setLoading(true);
                setLead(null);
                setError(null);
                setVersion((value) => value + 1);
              }}
            >
              {t("websiteLeads.retry")}
            </Button>
          )}
        </div>
      ) : (
        lead && (
          <>
            <div className="flex flex-wrap items-center gap-3">
              <h2 className="text-xl font-semibold text-gray-900 dark:text-gray-100">
                {lead.code}
              </h2>
              <LeadStatusBadge status={lead.status} />
              {lead.is_test && (
                <Badge color="light">{t("websiteLeads.test")}</Badge>
              )}
            </div>
            {lead.is_test && (
              <p className="rounded-lg bg-warning-50 p-4 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                {t("websiteLeads.testNotice")}
              </p>
            )}
            <div className="grid items-start gap-6 xl:grid-cols-2">
              <ComponentCard title={t("websiteLeads.customerTitle")}>
                <dl className="space-y-5 text-sm">
                  {[
                    ["name", lead.name],
                    ["product", lead.product_name],
                    [
                      "receivedAt",
                      formatLeadTime(lead.submitted_at ?? lead.created_at),
                    ],
                    [
                      "assignee",
                      lead.assignee?.name ?? t("websiteLeads.unassigned"),
                    ],
                    [
                      "recipient",
                      lead.assignee?.email ?? t("websiteLeads.unassigned"),
                    ],
                  ].map(([key, value]) => (
                    <div key={key}>
                      <dt className="text-gray-500 dark:text-gray-400">
                        {t(`websiteLeads.${key}`)}
                      </dt>
                      <dd className="mt-1 leading-6 font-medium break-words text-gray-900 dark:text-gray-100">
                        {value}
                      </dd>
                    </div>
                  ))}
                  <div>
                    <dt className="text-gray-500 dark:text-gray-400">
                      {t("websiteLeads.phone")}
                    </dt>
                    <dd className="mt-1">
                      <a
                        href={`tel:${lead.phone.replace(/[^+0-9]/g, "")}`}
                        className="font-medium text-brand-600 hover:underline dark:text-brand-400"
                      >
                        {lead.phone}
                      </a>
                    </dd>
                  </div>
                  <div>
                    <dt className="mb-2 text-gray-500 dark:text-gray-400">
                      {t("websiteLeads.email")}
                    </dt>
                    <dd>
                      <LeadMailStatus status={lead.mail_status} />
                    </dd>
                  </div>
                </dl>
                <p className="text-theme-xs leading-5 text-gray-500 dark:text-gray-400">
                  {t("websiteLeads.mailNotice")}
                </p>
              </ComponentCard>
              {editable ? (
                <LeadCareForm key={lead.id} lead={lead} onSaved={setLead} />
              ) : (
                <ComponentCard title={t("websiteLeads.careTitle")}>
                  <p className="text-sm leading-6 break-words whitespace-pre-wrap text-gray-700 dark:text-gray-300">
                    {lead.note || t("websiteLeads.noNote")}
                  </p>
                </ComponentCard>
              )}
            </div>
          </>
        )
      )}
    </div>
  );
}
