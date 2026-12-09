import { useId, useState } from "react";
import { useTranslation } from "react-i18next";
import KpsDatePicker from "@/components/common/KpsDatePicker";
import Label from "@/components/form/Label";
import Select from "@/components/form/Select";
import Button from "@/components/ui/button/Button";
import { isDateOnly } from "@/utils/dateOnly";
import type { AutomationFiltersValue } from "@/types/reportAutomation";

export default function AutomationFilters({
  value,
  onApply,
  onReload,
  loading,
}: {
  value: AutomationFiltersValue;
  onApply: (value: AutomationFiltersValue) => void;
  onReload: () => void;
  loading: boolean;
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportAutomation" });
  const id = useId();
  const [draft, setDraft] = useState(value);
  const valid =
    isDateOnly(draft.start_date) &&
    isDateOnly(draft.end_date) &&
    draft.end_date >= draft.start_date &&
    (Date.parse(draft.end_date) - Date.parse(draft.start_date)) / 86400000 <=
      92;
  const choices = (values: readonly string[], prefix: string) =>
    values.map((key) => ({
      value: key,
      label: t(key === "all" ? "all" : `${prefix}.${key}`),
    }));
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        if (valid && !loading) onApply(draft);
      }}
      className="space-y-4"
    >
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <div>
          <Label htmlFor={`${id}-start`}>{t("startDate")}</Label>
          <KpsDatePicker
            id={`${id}-start`}
            value={draft.start_date}
            onChange={(date) => setDraft({ ...draft, start_date: date })}
            maxDate={draft.end_date}
            ariaLabel={t("startDate")}
            placeholder={t("startDate")}
          />
        </div>
        <div>
          <Label htmlFor={`${id}-end`}>{t("endDate")}</Label>
          <KpsDatePicker
            id={`${id}-end`}
            value={draft.end_date}
            onChange={(date) => setDraft({ ...draft, end_date: date })}
            minDate={draft.start_date}
            ariaLabel={t("endDate")}
            placeholder={t("endDate")}
          />
        </div>
        <div>
          <Label htmlFor={`${id}-kind`}>{t("kind")}</Label>
          <Select
            id={`${id}-kind`}
            value={draft.kind}
            options={choices(["all", "daily", "weekly"], "kinds")}
            onChange={(kind) =>
              setDraft({
                ...draft,
                kind: kind as AutomationFiltersValue["kind"],
              })
            }
          />
        </div>
        <div>
          <Label htmlFor={`${id}-ai`}>{t("aiStatus")}</Label>
          <Select
            id={`${id}-ai`}
            value={draft.ai_status}
            options={choices(
              [
                "all",
                "pending",
                "waiting_daily",
                "running",
                "completed",
                "partial",
                "failed",
                "empty",
                "unknown",
              ],
              "statuses.ai",
            )}
            onChange={(ai_status) =>
              setDraft({
                ...draft,
                ai_status: ai_status as AutomationFiltersValue["ai_status"],
              })
            }
          />
        </div>
        <div>
          <Label htmlFor={`${id}-mail`}>{t("companyMailStatus")}</Label>
          <Select
            id={`${id}-mail`}
            value={draft.mail_status}
            options={choices(
              [
                "all",
                "not_due",
                "waiting",
                "pending",
                "accepted",
                "attention",
                "expired",
                "no_data",
              ],
              "statuses.mail",
            )}
            onChange={(mail_status) =>
              setDraft({
                ...draft,
                mail_status:
                  mail_status as AutomationFiltersValue["mail_status"],
              })
            }
          />
        </div>
      </div>
      {!valid ? (
        <p role="alert" className="text-sm text-error-600 dark:text-error-400">
          {t("invalidRange")}
        </p>
      ) : null}
      <div className="flex flex-wrap items-center gap-3">
        <Button type="submit" disabled={loading || !valid}>
          {t("apply")}
        </Button>
        <Button
          type="button"
          variant="outline"
          disabled={loading}
          onClick={onReload}
        >
          {t("reload")}
        </Button>
        <p className="text-xs text-gray-500 dark:text-gray-400">
          {t("filterHint")}
        </p>
      </div>
    </form>
  );
}
