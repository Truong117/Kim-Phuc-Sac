import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import Input from "@/components/form/input/InputField";
import Label from "@/components/form/Label";
import { useAuth } from "@/hooks/useAuth";
import { ApiServiceError } from "@/services/apiClient";
import {
  saveAiWalletTransaction,
  type AiCostAlertData,
  type AiWalletInput,
  type AiWalletKind,
} from "@/services/aiCostAlertService";
import { aiWalletMicros, aiWalletMoney } from "@/utils/aiWallet";

function restore(key: string): AiWalletInput | null {
  try {
    const value = JSON.parse(sessionStorage.getItem(key) ?? "null");
    return value &&
      ["topup", "reconcile"].includes(value.kind) &&
      typeof value.amount_usd === "string" &&
      aiWalletMicros(value.amount_usd) !== null &&
      typeof value.note === "string" &&
      value.note.length <= 250 &&
      typeof value.request_key === "string" &&
      /^[a-f0-9-]{36}$/i.test(value.request_key) &&
      (value.expected_checkpoint_id === null ||
        Number.isSafeInteger(value.expected_checkpoint_id))
      ? value
      : null;
  } catch {
    return null;
  }
}

export default function AiWalletActions({
  data,
  onSaved,
  onReload,
}: {
  data: AiCostAlertData;
  onSaved: (value: AiCostAlertData) => void;
  onReload: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiWallet" });
  const { currentUser } = useAuth();
  const key = `kps-ai-wallet:v1:${currentUser?.organization?.id}:${currentUser?.id}`;
  const [pending, setPending] = useState(() => restore(key));
  const [mode, setMode] = useState<AiWalletKind | null>(pending?.kind ?? null);
  const [amount, setAmount] = useState(pending?.amount_usd ?? "");
  const [note, setNote] = useState(pending?.note ?? "");
  const [base, setBase] = useState({
    id: data.balance?.checkpoint_id ?? null,
    remaining: data.balance?.remaining_microusd ?? null,
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [conflict, setConflict] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const request = useRef<AbortController | null>(null);
  const guard = useRef(false);
  useEffect(() => () => request.current?.abort(), []);
  const open = (kind: AiWalletKind) => {
    if (pending || guard.current) return;
    setMode(kind);
    setAmount("");
    setNote("");
    setError(null);
    setNotice(null);
    setConflict(false);
    setBase({
      id: data.balance?.checkpoint_id ?? null,
      remaining: data.balance?.remaining_microusd ?? null,
    });
  };
  const micros = aiWalletMicros(amount);
  const valid = micros !== null && (mode !== "topup" || micros > 0);
  const submit = async () => {
    if (guard.current || !mode || conflict) return;
    if (!pending && (!valid || (mode === "reconcile" && !note.trim()))) {
      setError(t(!valid ? "invalidAmount" : "reasonRequired"));
      return;
    }
    guard.current = true;
    setBusy(true);
    setError(null);
    setNotice(null);
    const controller = new AbortController();
    request.current = controller;
    const input: AiWalletInput = pending ?? {
      kind: mode,
      amount_usd: amount.trim().replace(",", "."),
      note: note.trim(),
      expected_checkpoint_id: base.id,
      request_key: crypto.randomUUID(),
    };
    try {
      try {
        sessionStorage.setItem(key, JSON.stringify(input));
      } catch {
        setError(t("storageError"));
        return;
      }
      setPending(input);
      const next = await saveAiWalletTransaction(input, controller.signal);
      if (controller.signal.aborted) return;
      sessionStorage.removeItem(key);
      setPending(null);
      setMode(null);
      setAmount("");
      setNote("");
      setNotice(
        t(input.kind === "topup" ? "topupSaved" : "reconcileSaved", {
          amount: aiWalletMoney(aiWalletMicros(input.amount_usd)!),
          balance: aiWalletMoney(next.balance!.remaining_microusd),
        }),
      );
      onSaved(next);
    } catch (err) {
      if (controller.signal.aborted) return;
      if (
        err instanceof ApiServiceError &&
        (err.status === 422 || err.status === 409)
      ) {
        sessionStorage.removeItem(key);
        setPending(null);
        if (err.status === 409) {
          setConflict(true);
          setError(t("conflict"));
          return;
        }
        setError(
          Object.values(err.validationErrors ?? {})
            .flat()
            .join(" ") || t("invalidAmount"),
        );
      } else {
        setError(t("unknownOutcome"));
      }
    } finally {
      guard.current = false;
      if (!controller.signal.aborted) setBusy(false);
    }
  };
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-3">
        <Button
          type="button"
          size="sm"
          disabled={!data.balance || busy || !!pending}
          onClick={() => open("topup")}
        >
          {t("topup")}
        </Button>
        <Button
          type="button"
          size="sm"
          variant="outline"
          disabled={busy || !!pending}
          onClick={() => open("reconcile")}
        >
          {t(data.balance ? "reconcile" : "initialize")}
        </Button>
      </div>
      {mode && (
        <form
          aria-label={t(mode)}
          onSubmit={(event) => {
            event.preventDefault();
            void submit();
          }}
          className="space-y-4 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800/40"
        >
          <div>
            <h3 className="font-semibold text-gray-900 dark:text-white">
              {t(mode)}
            </h3>
            <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">
              {t(`${mode}Help`)}
            </p>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <Label htmlFor="wallet-amount">
                {t(mode === "topup" ? "topupAmount" : "reconcileAmount")}
              </Label>
              <Input
                id="wallet-amount"
                inputMode="decimal"
                autoComplete="off"
                maxLength={16}
                required
                value={amount}
                disabled={busy || !!pending}
                onChange={(event) => {
                  setAmount(event.target.value);
                  setError(null);
                }}
              />
            </div>
            <div>
              <Label htmlFor="wallet-note">
                {t(mode === "topup" ? "note" : "reason")}
              </Label>
              <Input
                id="wallet-note"
                maxLength={250}
                required={mode === "reconcile"}
                value={note}
                disabled={busy || !!pending}
                onChange={(event) => setNote(event.target.value)}
              />
            </div>
          </div>
          {!pending && (
            <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
              <p>{t(mode === "topup" ? "afterTopup" : "afterReconcile")}</p>
              <p className="font-medium text-kps-primary tabular-nums dark:text-sidebar-selected">
                {valid
                  ? mode === "topup" && base.remaining !== null
                    ? `${aiWalletMoney(base.remaining)} + ${aiWalletMoney(micros!)} = ${aiWalletMoney(base.remaining + micros!)}`
                    : aiWalletMoney(micros!)
                  : "—"}
              </p>
            </div>
          )}
          {pending && (
            <p
              role="status"
              className="text-sm text-warning-800 dark:text-warning-200"
            >
              {t("pending")}
            </p>
          )}
          {error && (
            <p
              role="alert"
              className="text-sm text-error-600 dark:text-error-400"
            >
              {error}
            </p>
          )}
          <div className="flex flex-wrap gap-3">
            {conflict ? (
              <Button
                type="button"
                size="sm"
                onClick={() => {
                  setMode(null);
                  onReload();
                }}
              >
                {t("reload")}
              </Button>
            ) : (
              <Button
                type="submit"
                size="sm"
                disabled={busy || (!pending && !valid)}
              >
                {t(
                  busy
                    ? "saving"
                    : pending
                      ? "recover"
                      : mode === "topup"
                        ? "saveTopup"
                        : "saveReconcile",
                )}
              </Button>
            )}
            {!pending && (
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={busy}
                onClick={() => {
                  setMode(null);
                  setError(null);
                }}
              >
                {t("cancel")}
              </Button>
            )}
          </div>
        </form>
      )}
      {notice && (
        <p
          role="status"
          className="text-sm text-success-700 dark:text-success-400"
        >
          {notice}
        </p>
      )}
    </div>
  );
}
