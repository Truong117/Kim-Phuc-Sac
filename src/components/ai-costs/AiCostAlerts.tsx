import { useCallback, useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import ComponentCard from "@/components/common/ComponentCard";
import Button from "@/components/ui/button/Button";
import Input from "@/components/form/input/InputField";
import Label from "@/components/form/Label";
import { useAuth } from "@/hooks/useAuth";
import { ApiServiceError } from "@/services/apiClient";
import {
  readAiCostAlerts,
  saveAiCostAlerts,
  type AiCostAlertData,
} from "@/services/aiCostAlertService";
import AiCostWallet from "./AiCostWallet";

const when = (value: string) =>
  new Intl.DateTimeFormat("vi-VN", {
    dateStyle: "short",
    timeStyle: "short",
    timeZone: "Asia/Ho_Chi_Minh",
  }).format(new Date(value));
const validation = (error: unknown) =>
  error instanceof ApiServiceError && error.status === 422
    ? Object.values(error.validationErrors ?? {})
        .flat()
        .join(" ")
    : null;
export default function AiCostAlerts() {
  const { t } = useTranslation("common", { keyPrefix: "aiCostAlerts" });
  const { currentUser } = useAuth();
  return (
    <ComponentCard title={t("walletTitle")}>
      <AlertPanel key={`${currentUser?.organization?.id}:${currentUser?.id}`} />
    </ComponentCard>
  );
}

function AlertPanel() {
  const { t } = useTranslation("common", { keyPrefix: "aiCostAlerts" });
  const [data, setData] = useState<AiCostAlertData | null>(null);
  const [error, setError] = useState(false);
  const [loading, setLoading] = useState(true);
  const [notice, setNotice] = useState(false);
  const request = useRef<AbortController | null>(null);
  const load = useCallback(() => {
    request.current?.abort();
    const controller = new AbortController();
    request.current = controller;
    setLoading(true);
    setError(false);
    setNotice(false);
    readAiCostAlerts(controller.signal)
      .then((value) => {
        if (!controller.signal.aborted) setData(value);
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setData(null);
          setError(true);
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false);
      });
  }, []);
  useEffect(() => {
    const timer = setTimeout(load, 0);
    return () => {
      clearTimeout(timer);
      request.current?.abort();
    };
  }, [load]);
  return (
    <section
      aria-label={t("panel")}
      className="mt-5 space-y-5 text-sm text-gray-700 dark:text-gray-300"
    >
      <Button variant="outline" size="sm" disabled={loading} onClick={load}>
        {t("refresh")}
      </Button>
      {loading && <p role="status">{t("loading")}</p>}
      {error && (
        <p role="alert" className="text-error-600 dark:text-error-400">
          {t("loadError")}
        </p>
      )}
      {data && !data.schema_ready && (
        <p role="status" className="text-warning-700 dark:text-warning-300">
          {t("migration")}
        </p>
      )}
      {data?.schema_ready && (
        <>
          <AiCostWallet data={data} onSaved={setData} onReload={load} />
          <details className="rounded-xl border border-gray-200 p-4 dark:border-gray-800">
            <summary className="cursor-pointer font-medium text-gray-900 dark:text-white">
              {t("open")}
            </summary>
            <div className="mt-5 space-y-5">
              <div className="rounded-xl border border-warning-200 bg-warning-50 p-4 text-warning-800 dark:border-warning-800 dark:bg-warning-950/30 dark:text-warning-200">
                <p className="font-medium">{t("estimateTitle")}</p>
                <p className="mt-2">{t("estimateHelp")}</p>
              </div>
              <p>
                {t("recipients")}:{" "}
                {data.recipients.length
                  ? data.recipients
                      .map((user) => `${user.name} (${user.email})`)
                      .join("; ")
                  : t("noRecipients")}
              </p>
              {data.scheduler_mode === "off" && (
                <p
                  role="status"
                  className="text-warning-700 dark:text-warning-300"
                >
                  {t("schedulerOff")}
                </p>
              )}
              {data.last_error && (
                <p
                  role="status"
                  className="text-warning-700 dark:text-warning-300"
                >
                  {t("monitorError")}
                </p>
              )}
              <SettingsForm
                key={JSON.stringify(data.settings)}
                data={data}
                onSaved={(value) => {
                  setData(value);
                  setNotice(true);
                }}
              />
              {notice && <p role="status">{t("saved")}</p>}
              <div>
                <h3 className="mb-3 font-semibold">{t("historyTitle")}</h3>
                {data.alerts.length ? (
                  <ul className="space-y-3">
                    {data.alerts.map((alert) => (
                      <li
                        key={alert.id}
                        className="rounded-lg border border-gray-200 p-3 dark:border-gray-800"
                      >
                        <p className="font-medium">{alert.subject}</p>
                        <p className="mt-1 text-xs">
                          {when(alert.created_at)} ·{" "}
                          {t("delivery", {
                            accepted: alert.accepted,
                            total: alert.recipients,
                            attention: alert.attention,
                          })}
                        </p>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p>{t("emptyHistory")}</p>
                )}
              </div>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {data.last_checked_at
                  ? t("lastCheck", { time: when(data.last_checked_at) })
                  : t("notChecked")}
              </p>
            </div>
          </details>
        </>
      )}
    </section>
  );
}

function SettingsForm({
  data,
  onSaved,
}: {
  data: AiCostAlertData;
  onSaved: (data: AiCostAlertData) => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiCostAlerts" });
  const [draft, setDraft] = useState(() => ({
    ...data.settings,
    spike_min_usd: String(Number(data.settings.spike_min_usd)),
    low_balance_usd: String(Number(data.settings.low_balance_usd)),
    critical_balance_usd: String(Number(data.settings.critical_balance_usd)),
  }));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const action = useRef<AbortController | null>(null);
  const guard = useRef(false);
  useEffect(() => () => action.current?.abort(), []);
  const submit = async () => {
    if (guard.current) return;
    guard.current = true;
    const controller = new AbortController();
    action.current = controller;
    setBusy(true);
    setError(null);
    try {
      const next = await saveAiCostAlerts(draft, controller.signal);
      if (!controller.signal.aborted) {
        onSaved(next);
      }
    } catch (err) {
      if (!controller.signal.aborted)
        setError(validation(err) || t("saveError"));
    } finally {
      guard.current = false;
      if (!controller.signal.aborted) setBusy(false);
    }
  };
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        void submit();
      }}
      className="space-y-4 rounded-xl border border-gray-200 p-4 dark:border-gray-800"
    >
      <label className="flex items-center gap-3 font-medium">
        <input
          type="checkbox"
          checked={draft.enabled}
          disabled={busy}
          onChange={(event) =>
            setDraft({ ...draft, enabled: event.target.checked })
          }
          className="size-4 accent-kps-primary"
        />
        {t("enabled")}
      </label>
      <div className="grid gap-4 sm:grid-cols-2">
        {(
          [
            "spike_min_usd",
            "spike_multiplier",
            "low_balance_usd",
            "critical_balance_usd",
          ] as const
        ).map((key) => (
          <div key={key}>
            <Label htmlFor={`cost-alert-${key}`}>{t(key)}</Label>
            <Input
              id={`cost-alert-${key}`}
              type="number"
              min={key === "spike_multiplier" ? 2 : 0}
              max={key === "spike_multiplier" ? 20 : 9999999}
              step={key === "spike_multiplier" ? 1 : 0.01}
              required
              value={draft[key]}
              disabled={busy}
              onChange={(event) =>
                setDraft({
                  ...draft,
                  [key]:
                    key === "spike_multiplier"
                      ? Number(event.target.value)
                      : event.target.value,
                })
              }
            />
          </div>
        ))}
      </div>
      <p className="text-xs text-gray-500 dark:text-gray-400">
        {t("ruleHelp")}
      </p>
      <p className="text-xs text-gray-500 dark:text-gray-400">
        {t("spamHelp")}
      </p>
      {error && (
        <p role="alert" className="text-error-600 dark:text-error-400">
          {error}
        </p>
      )}
      <Button size="sm" type="submit" disabled={busy}>
        {t(busy ? "saving" : "save")}
      </Button>
    </form>
  );
}
