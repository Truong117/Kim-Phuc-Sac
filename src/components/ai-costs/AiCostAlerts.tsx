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
  saveAiBalanceCheckpoint,
  type AiCostAlertData,
} from "@/services/aiCostAlertService";
import { aiCostMoney } from "@/utils/aiCosts";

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
type Pending = { balance_usd: string; note: string; request_key: string };
const pendingFor = (key: string): Pending | null => {
  try {
    const value = JSON.parse(sessionStorage.getItem(key) ?? "null");
    return value &&
      typeof value.balance_usd === "string" &&
      typeof value.note === "string" &&
      typeof value.request_key === "string"
      ? value
      : null;
  } catch {
    return null;
  }
};

export default function AiCostAlerts() {
  const { t } = useTranslation("common", { keyPrefix: "aiCostAlerts" });
  const [open, setOpen] = useState(false);
  return (
    <ComponentCard title={t("title")}>
      <p className="mb-3 text-sm text-gray-600 dark:text-gray-400">
        {t("intro")}
      </p>
      <Button
        variant="outline"
        size="sm"
        aria-expanded={open}
        onClick={() => setOpen((value) => !value)}
      >
        {t(open ? "close" : "open")}
      </Button>
      {open && <AlertPanel />}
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
            <p role="status" className="text-warning-700 dark:text-warning-300">
              {t("schedulerOff")}
            </p>
          )}
          {data.last_error && (
            <p role="status" className="text-warning-700 dark:text-warning-300">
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
          {data.balance ? (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              {(
                [
                  ["remaining", data.balance.remaining_microusd],
                  ["reserved", data.balance.reserved_microusd],
                  ["available", data.balance.available_microusd],
                  ["uncertain", data.balance.uncertain_microusd],
                ] as const
              ).map(([key, value]) => (
                <div
                  key={key}
                  className="rounded-xl border border-gray-200 p-4 dark:border-gray-800"
                >
                  <p className="text-xs text-gray-500 dark:text-gray-400">
                    {t(key)}
                  </p>
                  <p
                    className="mt-2 font-semibold"
                    data-testid={`balance-${key}`}
                  >
                    {aiCostMoney(value)}
                  </p>
                </div>
              ))}
              <p className="sm:col-span-2 lg:col-span-4">
                {t("checkpointAt", { time: when(data.balance.recorded_at) })}
                {data.balance.stale && ` · ${t("stale")}`}
              </p>
            </div>
          ) : (
            <p>{t("noBalance")}</p>
          )}
          <BalanceForm onSaved={setData} />
          <div>
            <h3 className="mb-3 font-semibold">{t("checkpointsTitle")}</h3>
            {data.checkpoints.length ? (
              <ul className="space-y-2">
                {data.checkpoints.map((point) => (
                  <li key={point.id}>
                    {when(point.recorded_at)} ·{" "}
                    {aiCostMoney(point.balance_microusd)}
                    {point.note && ` · ${point.note}`}
                  </li>
                ))}
              </ul>
            ) : (
              <p>{t("emptyCheckpoints")}</p>
            )}
          </div>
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

function BalanceForm({
  onSaved,
}: {
  onSaved: (data: AiCostAlertData) => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiCostAlerts" });
  const { currentUser } = useAuth();
  const storageKey = `kps-ai-balance:${currentUser?.organization?.id}:${currentUser?.id}`;
  const [pending, setPending] = useState(() => pendingFor(storageKey));
  const [amount, setAmount] = useState(pending?.balance_usd ?? "");
  const [note, setNote] = useState(pending?.note ?? "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const guard = useRef(false);
  const action = useRef<AbortController | null>(null);
  useEffect(() => () => action.current?.abort(), []);
  const submit = async () => {
    if (guard.current) return;
    guard.current = true;
    const controller = new AbortController();
    action.current = controller;
    setBusy(true);
    setError(null);
    setSaved(false);
    try {
      const input = pending ?? {
        balance_usd: amount,
        note,
        request_key: crypto.randomUUID(),
      };
      sessionStorage.setItem(storageKey, JSON.stringify(input));
      setPending(input);
      const next = await saveAiBalanceCheckpoint(input, controller.signal);
      if (controller.signal.aborted) return;
      sessionStorage.removeItem(storageKey);
      setPending(null);
      setAmount("");
      setNote("");
      setSaved(true);
      onSaved(next);
    } catch (err) {
      if (controller.signal.aborted) return;
      if (
        err instanceof ApiServiceError &&
        (err.status === 422 || err.status === 409)
      ) {
        sessionStorage.removeItem(storageKey);
        setPending(null);
      }
      setError(validation(err) || t("checkpointError"));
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
      <h3 className="font-semibold">{t("checkpointTitle")}</h3>
      <p>{t("checkpointHelp")}</p>
      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <Label htmlFor="billing-balance">{t("balanceAmount")}</Label>
          <Input
            id="billing-balance"
            type="number"
            min={-9999999}
            max={9999999}
            step={0.01}
            required
            value={amount}
            disabled={busy || !!pending}
            onChange={(event) => setAmount(event.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="billing-note">{t("note")}</Label>
          <Input
            id="billing-note"
            value={note}
            maxLength={250}
            disabled={busy || !!pending}
            onChange={(event) => setNote(event.target.value)}
          />
        </div>
      </div>
      {pending && <p role="status">{t("pending")}</p>}
      {error && (
        <p role="alert" className="text-error-600 dark:text-error-400">
          {error}
        </p>
      )}
      {saved && <p role="status">{t("checkpointSaved")}</p>}
      <Button size="sm" type="submit" disabled={busy}>
        {t(busy ? "saving" : pending ? "recover" : "checkpointSave")}
      </Button>
    </form>
  );
}
