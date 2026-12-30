import { useState } from "react";
import { useTranslation } from "react-i18next";
import PageMeta from "@/components/common/PageMeta";
import PageBreadCrumb from "@/components/common/PageBreadCrumb";
import ComponentCard from "@/components/common/ComponentCard";
import KpsDatePicker from "@/components/common/KpsDatePicker";
import Label from "@/components/form/Label";
import Select from "@/components/form/Select";
import Button from "@/components/ui/button/Button";
import AiCostBreakdown from "@/components/ai-costs/AiCostBreakdown";
import { aiCostMoney, aiCostNumber } from "@/utils/aiCosts";
import AiCostAlerts from "@/components/ai-costs/AiCostAlerts";
import AssistantCosts from "@/components/chat/AssistantCosts";
import AiCostRecords from "@/components/ai-costs/AiCostRecords";
import {
  aiCostToday,
  initialAiCostFilters,
  useAiCosts,
  useAiCostFeatureLabel,
} from "@/hooks/useAiCosts";
import { formatAiReportDate } from "@/utils/aiReportDate";

export default function AiCosts() {
  const { t } = useTranslation("common", { keyPrefix: "aiCosts" });
  const featureLabel = useAiCostFeatureLabel();
  const { data, filters, options, loading, error, load } = useAiCosts();
  const [draft, setDraft] = useState(initialAiCostFilters);
  const [invalid, setInvalid] = useState(false);
  const featureChoices =
    draft.feature && !options.features.includes(draft.feature)
      ? [...options.features, draft.feature]
      : options.features;
  const modelChoices =
    draft.model && !options.models.includes(draft.model)
      ? [...options.models, draft.model]
      : options.models;
  const summary = data?.summary;
  const cards = summary
    ? [
        ["estimated", aiCostMoney(summary.estimated_cost_microusd)],
        ["tokens", aiCostNumber(summary.input_tokens + summary.output_tokens)],
        ["attempts", aiCostNumber(summary.attempts)],
        ["errorRecords", aiCostNumber(summary.failed + summary.rejected)],
      ]
    : [];

  return (
    <>
      <PageMeta
        title={`${t("title")} | KIM PHỤC SẮC`}
        description={t("subtitle")}
      />
      <PageBreadCrumb pageTitle={t("title")} headingLevel={1} />
      <AssistantCosts>
      <div className="space-y-6 pb-8 kps-ai-theme">
        <div className="space-y-2 text-sm text-gray-600 dark:text-gray-400">
          <p>{t("subtitle")}</p>
          <p className="font-medium text-kps-primary dark:text-sidebar-selected">
            {t("freeRefresh")}
          </p>
        </div>
        <AiCostAlerts />
        <ComponentCard title={t("filters")}>
          <form
            onSubmit={(event) => {
              event.preventDefault();
              const days =
                (Date.parse(draft.end_date) - Date.parse(draft.start_date)) /
                86400000;
              if (
                !Number.isFinite(days) ||
                days < 0 ||
                days > 92 ||
                draft.end_date > aiCostToday()
              ) {
                setInvalid(true);
                return;
              }
              setInvalid(false);
              load({ ...draft, page: 1 });
            }}
          >
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <div>
                <Label htmlFor="cost-start">{t("from")}</Label>
                <KpsDatePicker
                  id="cost-start"
                  value={draft.start_date}
                  ariaLabel={t("from")}
                  placeholder={t("from")}
                  dialogLabel={t("from")}
                  maxDate={draft.end_date || aiCostToday()}
                  disabled={loading}
                  className="[&_[role=dialog]]:start-0 [&_[role=dialog]]:end-auto"
                  onChange={(start_date) => setDraft({ ...draft, start_date })}
                />
              </div>
              <div>
                <Label htmlFor="cost-end">{t("to")}</Label>
                <KpsDatePicker
                  id="cost-end"
                  value={draft.end_date}
                  ariaLabel={t("to")}
                  placeholder={t("to")}
                  dialogLabel={t("to")}
                  minDate={draft.start_date}
                  maxDate={aiCostToday()}
                  disabled={loading}
                  className="[&_[role=dialog]]:start-0 [&_[role=dialog]]:end-auto"
                  onChange={(end_date) => setDraft({ ...draft, end_date })}
                />
              </div>
              <div>
                <Label htmlFor="cost-feature">{t("feature")}</Label>
                <Select
                  id="cost-feature"
                  value={draft.feature}
                  allowClear
                  placeholder={t("allFeatures")}
                  options={featureChoices.map((value) => ({
                    value,
                    label: featureLabel(value),
                  }))}
                  onChange={(feature) => setDraft({ ...draft, feature })}
                />
              </div>
              <div>
                <Label htmlFor="cost-model">{t("model")}</Label>
                <Select
                  id="cost-model"
                  value={draft.model}
                  allowClear
                  placeholder={t("allModels")}
                  options={modelChoices.map((value) => ({
                    value,
                    label: value,
                  }))}
                  onChange={(model) => setDraft({ ...draft, model })}
                />
              </div>
            </div>
            <div className="mt-4 flex flex-wrap items-center gap-3">
              <Button
                type="submit"
                size="sm"
                disabled={loading}
                className="focus-visible:ring-3 focus-visible:ring-kps-primary/25 focus-visible:outline-none"
              >
                {t("apply")}
              </Button>
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={loading}
                onClick={() => load()}
              >
                {t("refresh")}
              </Button>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("dateHelp")}
              </p>
            </div>
            {invalid && (
              <p
                role="alert"
                className="mt-3 text-sm text-error-600 dark:text-error-400"
              >
                {t("errors.invalid")}
              </p>
            )}
          </form>
        </ComponentCard>
        {loading && (
          <p role="status" className="text-sm text-gray-600 dark:text-gray-400">
            {t("loading")}
          </p>
        )}
        {error && (
          <p
            role="alert"
            className="text-sm text-error-600 dark:text-error-400"
          >
            {t(`errors.${error}`)}
          </p>
        )}
        {data && summary && (
          <>
            <p className="text-sm text-gray-600 dark:text-gray-400">
              {t("period", {
                start: formatAiReportDate(data.period.start_date),
                end: formatAiReportDate(data.period.end_date),
                environment: data.environment,
              })}
              <span className="mt-1 block">
                {t("updated", {
                  time: new Intl.DateTimeFormat("vi-VN", {
                    timeZone: data.period.timezone,
                    dateStyle: "short",
                    timeStyle: "short",
                  }).format(new Date(data.fetched_at)),
                })}
              </span>
            </p>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              {cards.map(([key, value]) => (
                <div
                  key={key}
                  className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/3"
                >
                  <p className="text-sm text-gray-500 dark:text-gray-400">
                    {t(key)}
                  </p>
                  <p
                    className="mt-2 text-xl font-semibold break-words text-gray-900 dark:text-white"
                    data-testid={`cost-${key}`}
                  >
                    {value}
                  </p>
                </div>
              ))}
            </div>
            <div className="space-y-2 rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm leading-6 text-warning-900 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
              <p className="font-semibold">{t("notBilling")}</p>
              <p>
                {t("coverage", {
                  records: summary.records,
                  missing: summary.missing_usage,
                  retries: summary.retried_records,
                  running: summary.running,
                })}
              </p>
              <p>
                {t("reservedNote", {
                  amount: aiCostMoney(summary.reserved_cost_microusd),
                })}
              </p>
              <details>
                <summary className="cursor-pointer font-medium">
                  {t("howToRead")}
                </summary>
                <p className="mt-2">{t("accuracy")}</p>
                <p className="mt-2">{t("cacheNote")}</p>
              </details>
            </div>
            {summary.records === 0 ? (
              <p className="text-sm text-gray-600 dark:text-gray-400">
                {t("empty")}
              </p>
            ) : (
              <>
                <AiCostBreakdown
                  title={t("byFeature")}
                  rows={data.features}
                  kind="feature"
                />
                <AiCostBreakdown
                  title={t("byModel")}
                  rows={data.models}
                  kind="model"
                />
                <AiCostBreakdown
                  title={t("byDay")}
                  rows={data.daily}
                  kind="day"
                />
                <AiCostRecords
                  data={data}
                  onPage={(page) => load({ ...filters, page })}
                />
              </>
            )}
          </>
        )}
      </div>
      </AssistantCosts>
    </>
  );
}
