import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import ComponentCard from "@/components/common/ComponentCard";
import Button from "@/components/ui/button/Button";
import { useModal } from "@/hooks/useModal";
import { ApiServiceError } from "@/services/apiClient";
import { getReportAutomation } from "@/services/reportAutomationService";
import {
  addDaysToDateOnly,
  dateOnlyInTimeZone,
  formatDateOnly,
} from "@/utils/dateOnly";
import { automationTime } from "@/utils/reportAutomation";
import type {
  AutomationCycle,
  AutomationFiltersValue,
  AutomationPage,
} from "@/types/reportAutomation";
import AutomationFilters from "./AutomationFilters";
import AutomationCycleCard from "./AutomationCycleCard";
import AutomationRecipients from "./AutomationRecipients";
import AutomationPagination from "./AutomationPagination";

export default function ReportAutomationMonitor() {
  const { t } = useTranslation("common", { keyPrefix: "reportAutomation" });
  const [request, setRequest] = useState(() => {
    const today = dateOnlyInTimeZone();
    const filters: AutomationFiltersValue = {
      start_date: addDaysToDateOnly(today, -29),
      end_date: today,
      kind: "all",
      ai_status: "all",
      mail_status: "all",
    };
    return { filters, page: 1, version: 0 };
  });
  const [result, setResult] = useState<{
    request: typeof request;
    data: AutomationPage | null;
    forbidden: boolean;
  } | null>(null);
  const [selected, setSelected] = useState<AutomationCycle | null>(null);
  const detail = useModal();
  useEffect(() => {
    const controller = new AbortController();
    getReportAutomation(request.filters, request.page, controller.signal)
      .then(({ data }) => {
        if (!controller.signal.aborted)
          setResult({ request, data, forbidden: false });
      })
      .catch((error: unknown) => {
        if (!controller.signal.aborted)
          setResult({
            request,
            data: null,
            forbidden: error instanceof ApiServiceError && error.status === 403,
          });
      });
    return () => controller.abort();
  }, [request]);
  const current = result?.request === request ? result : null;
  const data = current?.data;
  const loading = current === null;
  const reload = () => setRequest({ ...request, version: request.version + 1 });
  return (
    <section aria-label={t("title")} className="space-y-5 kps-ai-theme">
      <ComponentCard title={t("title")} desc={t("description")}>
        <p className="rounded-lg bg-kps-primary/5 p-3 text-sm leading-6 text-gray-700 dark:bg-kps-primary/15 dark:text-gray-200">
          {t("readOnlyHint")}
        </p>
        <AutomationFilters
          value={request.filters}
          loading={loading}
          onApply={(filters) =>
            setRequest({ filters, page: 1, version: request.version + 1 })
          }
          onReload={reload}
        />
      </ComponentCard>
      {loading ? (
        <p role="status" className="text-sm text-gray-600 dark:text-gray-300">
          {t("loading")}
        </p>
      ) : !data ? (
        <div
          role="alert"
          className="space-y-3 text-sm text-error-600 dark:text-error-400"
        >
          <p>{t(current.forbidden ? "forbidden" : "loadError")}</p>
          <Button type="button" variant="outline" onClick={reload}>
            {t("reload")}
          </Button>
        </div>
      ) : !data.schema_ready ? (
        <p className="rounded-lg bg-warning-50 p-4 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
          {t("setupRequired")}
        </p>
      ) : (
        <>
          <div className="space-y-2 text-xs leading-6 text-gray-600 dark:text-gray-300">
            <p>
              {t("appliedRange", {
                start: formatDateOnly(request.filters.start_date),
                end: formatDateOnly(request.filters.end_date),
              })}
            </p>
            <p>{t("asOf", { time: automationTime(data.as_of) })}</p>
            <p>
              {t("switches", {
                ai: t(data.automation_enabled ? "enabled" : "disabled"),
                company: t(data.company_mail_enabled ? "enabled" : "disabled"),
                personal: t(
                  data.personal_mail_enabled ? "enabled" : "disabled",
                ),
                scheduler: t(`schedulerModes.${data.scheduler_mode}`, {
                  defaultValue: t("schedulerModes.unknown"),
                }),
              })}
            </p>
            <p>{t("statusHint")}</p>
            {!data.personal_schema_ready ? (
              <p className="text-warning-700 dark:text-warning-400">
                {t("personalSetupRequired")}
              </p>
            ) : null}
          </div>
          <dl
            aria-label={t("summaryLabel")}
            className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"
          >
            {(
              ["total", "ai_attention", "mail_attention", "expired"] as const
            ).map((key) => (
              <div
                key={key}
                className="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"
              >
                <dt className="text-xs text-gray-500 dark:text-gray-400">
                  {t(`summary.${key}`)}
                </dt>
                <dd className="mt-2 text-xl font-semibold text-gray-900 dark:text-white">
                  {data.summary[key]}
                </dd>
              </div>
            ))}
          </dl>
          {data.cycles.length === 0 ? (
            <p className="rounded-xl border border-gray-200 p-5 text-sm leading-6 text-gray-600 dark:border-gray-700 dark:text-gray-300">
              {t("empty")}
            </p>
          ) : (
            <div
              role="region"
              tabIndex={0}
              aria-label={t("cycleList")}
              className="custom-scrollbar max-h-160 space-y-4 overflow-y-auto rounded-xl pe-2 focus-visible:outline-2 focus-visible:outline-kps-primary"
            >
              {data.cycles.map((cycle) => (
                <AutomationCycleCard
                  key={cycle.id}
                  cycle={cycle}
                  onRecipients={() => {
                    setSelected(cycle);
                    detail.openModal();
                  }}
                />
              ))}
            </div>
          )}
          <AutomationPagination
            meta={data.meta}
            label={t("pagination")}
            onPage={(page) => setRequest({ ...request, page })}
          />
        </>
      )}
      {detail.isOpen && selected ? (
        <AutomationRecipients
          key={selected.id}
          cycle={selected}
          onClose={detail.closeModal}
        />
      ) : null}
    </section>
  );
}
