import PageBreadCrumb from "@/components/common/PageBreadCrumb";
import PageMeta from "@/components/common/PageMeta";
import Button from "@/components/ui/button/Button";
import LeadDetail from "@/components/website-leads/LeadDetail";
import LeadList from "@/components/website-leads/LeadList";
import Forbidden from "@/pages/OtherPage/Forbidden";
import {
  getWebsiteLeadCapabilities,
  websiteLeadsEnabled,
} from "@/services/websiteLeadService";
import type { WebsiteLeadCapabilities } from "@/types/websiteLeads";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { useParams } from "react-router";

export default function WebsiteLeads() {
  const { t } = useTranslation();
  const { id } = useParams<{ id: string }>();
  const [capabilities, setCapabilities] =
    useState<WebsiteLeadCapabilities | null>(null);
  const [error, setError] = useState(false);
  const [version, setVersion] = useState(0);
  const numericId = Number(id);

  useEffect(() => {
    if (!websiteLeadsEnabled) return;
    const controller = new AbortController();
    void getWebsiteLeadCapabilities(controller.signal)
      .then(setCapabilities)
      .catch(() => {
        if (!controller.signal.aborted) setError(true);
      });
    return () => controller.abort();
  }, [version]);

  const enabled = websiteLeadsEnabled && capabilities?.enabled;
  return (
    <>
      <PageMeta
        title={`${t("websiteLeads.title")} | KIM PHỤC SẮC`}
        description={t("websiteLeads.description")}
      />
      <PageBreadCrumb pageTitle={t("websiteLeads.title")} />
      {!websiteLeadsEnabled || capabilities?.enabled === false ? (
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
              setVersion((value) => value + 1);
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
        enabled && (
          <div className="space-y-6">
            <p className="max-w-3xl text-sm leading-6 text-gray-600 dark:text-gray-400">
              {t("websiteLeads.description")}
            </p>
            {id ? (
              Number.isSafeInteger(numericId) && numericId > 0 ? (
                <LeadDetail
                  key={numericId}
                  id={numericId}
                  editable={capabilities.can_manage || capabilities.can_receive}
                />
              ) : (
                <p role="alert" className="text-gray-600 dark:text-gray-400">
                  {t("websiteLeads.notFound")}
                </p>
              )
            ) : (
              <LeadList />
            )}
          </div>
        )
      )}
    </>
  );
}
