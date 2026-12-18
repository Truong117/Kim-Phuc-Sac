import { CheckCircleIcon, MultiUserIcon, PencilIcon } from "@/icons";
import type { WebsiteLead, WebsiteLeadCrm } from "@/types/websiteLeads";
import { formatLeadTime } from "@/utils/websiteLeads";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import type { LeadAction } from "./LeadActionModal";
import { LeadMailStatus, LeadStatusBadge } from "./LeadStatusBadge";

interface LeadOverviewProps {
  lead: WebsiteLead;
  crm?: WebsiteLeadCrm;
  canAssign: boolean;
  saving: boolean;
  openAction: (action: LeadAction) => void;
}

const actionClass =
  "inline-flex items-center gap-1 rounded font-semibold text-brand-600 hover:underline focus-visible:outline-brand-500 disabled:cursor-not-allowed disabled:opacity-50 dark:text-brand-300";

export default function LeadOverview({
  lead,
  crm,
  canAssign,
  saving,
  openAction,
}: LeadOverviewProps) {
  const { t } = useTranslation();
  const pending = ["queued", "sending"].includes(
    lead.mail_status.toLowerCase(),
  );
  const reviewCustomer = crm && lead.assignee && lead.status !== "NO_INTEREST";

  return (
    <section className="rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-5 py-4 dark:border-gray-800">
        <div>
          <h2 className="text-lg font-semibold text-gray-900 dark:text-white">
            {lead.name}
          </h2>
          <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">
            {lead.code} · {t("websiteLeads.panel.source")} ·{" "}
            {formatLeadTime(lead.submitted_at ?? lead.created_at)}
          </p>
        </div>
        <LeadStatusBadge status={lead.status} />
      </div>
      <div className="space-y-4 p-5">
        {lead.is_test && (
          <p className="rounded-lg bg-warning-50 p-3 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
            {t("websiteLeads.testNotice")}
          </p>
        )}
        <dl className="grid grid-cols-2 gap-3 text-theme-xs text-gray-500 sm:gap-4 dark:text-gray-400 [&_dd]:mt-1 [&_dd]:text-sm [&_dd]:font-medium [&_dd]:text-gray-900 dark:[&_dd]:text-gray-100">
          <div>
            <dt>{t("websiteLeads.phone")}</dt>
            <dd>
              {lead.is_test ? (
                lead.phone
              ) : (
                <a
                  href={`tel:${lead.phone.replace(/[^+0-9]/g, "")}`}
                  className="hover:underline"
                >
                  {lead.phone}
                </a>
              )}
            </dd>
          </div>
          <div>
            <dt>{t("websiteLeads.product")}</dt>
            <dd>{lead.product_name}</dd>
          </div>
          <div>
            <dt>{t("websiteLeads.assignee")}</dt>
            <dd className="flex flex-wrap items-center gap-x-3 gap-y-1">
              {lead.assignee?.name ?? t("websiteLeads.unassigned")}
              {canAssign && !crm?.customer && (
                <button
                  type="button"
                  className={actionClass}
                  disabled={saving || pending}
                  title={
                    pending ? t("websiteLeads.panel.mailPending") : undefined
                  }
                  onClick={() => openAction({ kind: "assign" })}
                >
                  <PencilIcon className="size-4" aria-hidden="true" />
                  {t(
                    lead.assignee
                      ? "websiteLeads.panel.change"
                      : "websiteLeads.panel.assign",
                  )}
                </button>
              )}
            </dd>
          </div>
          <div>
            <dt>{t("websiteLeads.email")}</dt>
            <dd>
              <LeadMailStatus status={lead.mail_status} />
            </dd>
          </div>
        </dl>
        {crm?.customer ? (
          <div className="flex items-center gap-2 rounded-lg bg-brand-50 p-3 pe-16 dark:bg-brand-500/10">
            <CheckCircleIcon
              className="size-5 shrink-0 text-brand-600 dark:text-brand-300"
              aria-hidden="true"
            />
            <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1">
              <span>
                {t("websiteLeads.panel.linked", { code: crm.customer.code })}
              </span>
              <Link
                to={`/customers/${crm.customer.id}`}
                className={actionClass}
              >
                {t("websiteLeads.panel.view")}
              </Link>
            </div>
          </div>
        ) : reviewCustomer && (crm.matches.length > 0 || crm.blocked) ? (
          <div className="space-y-2 rounded-lg bg-brand-50 p-3 dark:bg-brand-500/10">
            {crm.matches.length > 0 && (
              <p className="flex items-center gap-2 font-semibold">
                <MultiUserIcon
                  className="size-5 shrink-0 text-brand-600 dark:text-brand-300"
                  aria-hidden="true"
                />
                {t("websiteLeads.panel.match")}
              </p>
            )}
            {crm.matches.map((customer) => (
              <div
                key={customer.id}
                className="flex flex-wrap items-center justify-between gap-2 pe-16"
              >
                <span className="text-theme-xs text-gray-600 dark:text-gray-300">
                  {customer.name} · {customer.code}
                </span>
                {customer.can_link && (
                  <button
                    type="button"
                    className={actionClass}
                    disabled={saving}
                    onClick={() => openAction({ kind: "link", customer })}
                  >
                    {t("websiteLeads.panel.link")}
                  </button>
                )}
              </div>
            ))}
            {!crm.matches.some((match) => match.can_link) && (
              <p className="text-theme-xs text-gray-600 dark:text-gray-300">
                {t("websiteLeads.panel.unavailable")}
              </p>
            )}
          </div>
        ) : null}
        <details className="text-theme-xs text-gray-500 dark:text-gray-400">
          <summary className="cursor-pointer">
            {t("websiteLeads.panel.mailHelp")}
          </summary>
          <p className="mt-1">{t("websiteLeads.mailNotice")}</p>
        </details>
      </div>
    </section>
  );
}
