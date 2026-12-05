import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import { useAiCostFeatureLabel } from "@/hooks/useAiCosts";
import {
  readAiWalletHistory,
  type AiWalletHistoryPage,
} from "@/services/aiCostAlertService";
import { aiWalletMoney, aiWalletWhen } from "@/utils/aiWallet";

export default function AiWalletHistory({
  initial,
}: {
  initial: AiWalletHistoryPage;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiWallet" });
  const featureLabel = useAiCostFeatureLabel();
  const [history, setHistory] = useState(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const request = useRef<AbortController | null>(null);
  const guard = useRef(false);
  useEffect(() => () => request.current?.abort(), []);
  const more = async () => {
    if (guard.current || !history.next_cursor) return;
    guard.current = true;
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    setError(false);
    try {
      const next = await readAiWalletHistory(
        history.next_cursor,
        controller.signal,
      );
      if (!controller.signal.aborted)
        setHistory((current) => ({
          entries: [
            ...current.entries,
            ...next.entries.filter(
              (entry) => !current.entries.some((old) => old.id === entry.id),
            ),
          ],
          next_cursor: next.next_cursor,
        }));
    } catch {
      if (!controller.signal.aborted) setError(true);
    } finally {
      guard.current = false;
      if (!controller.signal.aborted) setBusy(false);
    }
  };
  return (
    <section
      aria-label={t("historyTitle")}
      className="border-t border-gray-200 pt-5 dark:border-gray-800"
    >
      <h3 className="font-semibold text-gray-900 dark:text-white">
        {t("historyTitle")}
      </h3>
      <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
        {t("historyHelp")}
      </p>
      {history.entries.length ? (
        <ul
          aria-label={t("historyTitle")}
          tabIndex={0}
          className="mt-3 custom-scrollbar max-h-96 divide-y divide-gray-200 overflow-y-auto overscroll-y-contain pe-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-kps-primary sm:max-h-120 dark:divide-gray-800"
        >
          {history.entries.map((entry) => (
            <li
              key={entry.id}
              className="grid grid-cols-[minmax(0,1fr)_auto] gap-3 py-4 text-sm"
            >
              <div className="min-w-0 break-words">
                <p className="font-medium text-gray-900 dark:text-white">
                  {t(`entry.${entry.kind}`)}
                </p>
                <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                  {aiWalletWhen(entry.occurred_at)} ·{" "}
                  {entry.actor_name || t("system")}
                </p>
                {entry.note && (
                  <p className="mt-1 text-xs whitespace-pre-wrap text-gray-500 dark:text-gray-400">
                    {entry.note}
                  </p>
                )}
                {entry.feature && (
                  <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {featureLabel(entry.feature)}
                    {entry.measured === false && ` · ${t("missingUsage")}`}
                  </p>
                )}
                {entry.balance_before_microusd !== null && (
                  <details className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    <summary className="cursor-pointer">
                      {t("changeDetails")}
                    </summary>
                    <p className="mt-1">
                      {aiWalletMoney(entry.balance_before_microusd)} →{" "}
                      {aiWalletMoney(entry.balance_after_microusd!)}
                    </p>
                  </details>
                )}
              </div>
              <div className="max-w-44 text-end tabular-nums">
                <p
                  className={
                    entry.delta_microusd !== null && entry.delta_microusd > 0
                      ? "text-success-700 dark:text-success-400"
                      : "text-gray-900 dark:text-white"
                  }
                >
                  {entry.delta_microusd === null
                    ? t("legacyAdjustment")
                    : `${entry.delta_microusd > 0 ? "+" : ""}${aiWalletMoney(entry.delta_microusd)}`}
                </p>
                <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                  {entry.balance_after_microusd === null
                    ? t("beforeInitialization")
                    : t("afterBalance", {
                        amount: aiWalletMoney(entry.balance_after_microusd),
                      })}
                </p>
              </div>
            </li>
          ))}
        </ul>
      ) : (
        <p className="mt-3 text-sm text-gray-500 dark:text-gray-400">
          {t("emptyHistory")}
        </p>
      )}
      {error && (
        <p
          role="alert"
          className="my-3 text-sm text-error-600 dark:text-error-400"
        >
          {t("historyError")}
        </p>
      )}
      {history.next_cursor && (
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={busy}
          onClick={() => void more()}
        >
          {t(busy ? "loading" : "more")}
        </Button>
      )}
    </section>
  );
}
