import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router";
import PageBreadCrumb from "@/components/common/PageBreadCrumb";
import PageMeta from "@/components/common/PageMeta";
import Button from "@/components/ui/button/Button";
import { useAuth } from "@/hooks/useAuth";
import { useAuthorization } from "@/hooks/useAuthorization";
import Forbidden from "@/pages/OtherPage/Forbidden";
import WebsiteLeads from "@/pages/WebsiteLeads/WebsiteLeads";
import {
  getWebsiteLeadCapabilities,
  websiteLeadsEnabled,
} from "@/services/websiteLeadService";
import type { WebsiteLeadCapabilities } from "@/types/websiteLeads";
import CrmCustomers from "./CrmCustomers";

type Props = { tab: "customers" | "leads" };

export default function CustomersWorkspace({ tab }: Props) {
  const { currentUser } = useAuth();
  const { canNavigate } = useAuthorization();
  const withLeads = websiteLeadsEnabled && canNavigate("website-leads");
  return (
    <Workspace
      key={[
        currentUser?.id,
        currentUser?.organization?.id,
        tab,
        withLeads,
      ].join(":")}
      tab={tab}
      withLeads={withLeads}
    />
  );
}

function Workspace({ tab, withLeads }: Props & { withLeads: boolean }) {
  const { t } = useTranslation();
  const { canNavigate } = useAuthorization();
  const [capabilities, setCapabilities] =
    useState<WebsiteLeadCapabilities | null>(null);
  const [newCount, setNewCount] = useState<number>();
  const [error, setError] = useState(false);
  const [version, setVersion] = useState(0);

  useEffect(() => {
    if (!withLeads) return;
    const controller = new AbortController();
    void getWebsiteLeadCapabilities(controller.signal)
      .then((data) => {
        if (controller.signal.aborted) return;
        setCapabilities(data);
        setError(false);
      })
      .catch(() => {
        if (!controller.signal.aborted) setError(true);
      });
    return () => controller.abort();
  }, [withLeads, version]);

  const count = newCount ?? capabilities?.new_count ?? 0;
  const title = t("crm.title");
  const tabClass =
    "flex min-h-11 items-center gap-1 border-b-2 border-transparent px-0.5 text-xs font-medium text-gray-600 hover:text-kps-primary aria-[current=page]:border-kps-primary aria-[current=page]:font-semibold aria-[current=page]:text-kps-primary sm:gap-2 sm:px-2 sm:text-sm dark:text-gray-400 dark:hover:text-brand-200 dark:aria-[current=page]:border-brand-300 dark:aria-[current=page]:text-brand-200";
  return (
    <>
      <PageMeta
        title={title + " | KIM PHỤC SẮC"}
        description={t(
          tab === "leads" ? "websiteLeads.description" : "crm.description",
        )}
      />
      <PageBreadCrumb pageTitle={title} />
      <div className="space-y-4 kps-ai-theme">
        {withLeads &&
          canNavigate("customers") &&
          capabilities?.enabled !== false &&
          capabilities?.can_view !== false && (
            <nav
              aria-label={title}
              className="flex justify-between gap-1 border-b border-gray-200 sm:justify-start sm:gap-4 dark:border-gray-800"
            >
              <Link
                className={tabClass}
                aria-current={tab === "customers" ? "page" : undefined}
                to="/customers"
              >
                {t("crm.list")}
              </Link>
              <Link
                className={tabClass}
                aria-current={tab === "leads" ? "page" : undefined}
                to="/website-leads"
              >
                {t("websiteLeads.title")}
                {count > 0 && (
                  <span
                    className="rounded-full bg-kps-primary/10 px-1.5 py-0.5 text-xs font-semibold text-kps-primary dark:bg-brand-300/15 dark:text-brand-200"
                    title={t("websiteLeads.newCount", { count })}
                  >
                    {count}
                  </span>
                )}
              </Link>
            </nav>
          )}
        {tab === "customers" ? (
          <CrmCustomers
            withLeads={withLeads}
            onLeadCompleted={
              withLeads &&
              !error &&
              capabilities?.enabled &&
              capabilities.can_view
                ? () => setVersion((value) => value + 1)
                : undefined
            }
          />
        ) : !withLeads || capabilities?.enabled === false ? (
          <p className="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400">
            {t("websiteLeads.disabled")}
          </p>
        ) : error ? (
          <div className="space-y-4">
            <p
              role="alert"
              className="text-sm text-error-600 dark:text-error-400"
            >
              {t("websiteLeads.loadError")}
            </p>
            <Button
              variant="outline"
              onClick={() => {
                setError(false);
                setVersion((v) => v + 1);
              }}
            >
              {t("websiteLeads.retry")}
            </Button>
          </div>
        ) : !capabilities ? (
          <p
            role="status"
            className="py-10 text-center text-gray-500 dark:text-gray-400"
          >
            {t("websiteLeads.loading")}
          </p>
        ) : !capabilities.can_view ? (
          <Forbidden />
        ) : (
          <WebsiteLeads capabilities={capabilities} onNewCount={setNewCount} />
        )}
      </div>
    </>
  );
}
