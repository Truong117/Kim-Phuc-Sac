import { useTranslation } from "react-i18next";
import type { AiCostAlertData } from "@/services/aiCostAlertService";
import {
  aiWalletAmount,
  aiWalletMicros,
  aiWalletMoney,
  aiWalletWhen,
} from "@/utils/aiWallet";
import AiWalletActions from "./AiWalletActions";
import AiWalletHistory from "./AiWalletHistory";

export default function AiCostWallet({
  data,
  onSaved,
  onReload,
}: {
  data: AiCostAlertData;
  onSaved: (value: AiCostAlertData) => void;
  onReload: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiWallet" });
  const balance = data.balance;
  const available = balance?.available_microusd;
  const critical =
    available !== undefined &&
    available <= (aiWalletMicros(data.settings.critical_balance_usd) ?? 0);
  const low =
    available !== undefined &&
    available <= (aiWalletMicros(data.settings.low_balance_usd) ?? 0);
  return (
    <section aria-label={t("title")} className="space-y-4">
      <div
        data-testid="wallet-balance-card"
        className="grid items-center gap-6 rounded-xl border border-gray-200 bg-white p-5 sm:grid-cols-2 sm:p-6 dark:border-gray-700 dark:bg-gray-900"
      >
        <div>
          <p className="text-sm text-kps-primary dark:text-sidebar-selected">
            {t("balance")}
          </p>
          <p
            data-testid="balance-remaining"
            aria-live="polite"
            className="mt-2 break-words text-gray-900 tabular-nums dark:text-white"
          >
            {balance ? (
              <>
                <span className="text-title-md font-medium">
                  {aiWalletAmount(balance.remaining_microusd)}
                </span>{" "}
                <span className="text-sm text-gray-500 dark:text-gray-400">
                  USD
                </span>
              </>
            ) : (
              <span className="text-title-md font-medium">
                {t("unknownBalance")}
              </span>
            )}
          </p>
        </div>
        <dl className="space-y-3 border-t border-gray-200 pt-4 sm:border-s sm:border-t-0 sm:ps-6 sm:pt-0 dark:border-gray-700">
          {(
            [
              ["reserved", balance?.reserved_microusd],
              ["available", available],
            ] as const
          ).map(([key, value]) => (
            <div
              key={key}
              className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
            >
              <dt className="text-sm text-gray-500 dark:text-gray-400">
                {t(key)}
              </dt>
              <dd
                data-testid={`balance-${key}`}
                className="font-medium text-gray-900 tabular-nums dark:text-white"
              >
                {value === undefined
                  ? t("unknownBalance")
                  : aiWalletMoney(value)}
              </dd>
            </div>
          ))}
        </dl>
      </div>
      <p className="text-xs text-gray-500 dark:text-gray-400">
        {balance?.verified_at
          ? t("verifiedAt", { time: aiWalletWhen(balance.verified_at) })
          : t("neverVerified")}
        {balance?.stale && ` · ${t("stale")}`}
      </p>
      {low && (
        <p
          role="status"
          className="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-950/30 dark:text-warning-200"
        >
          {t(critical ? "criticalWarning" : "lowWarning", {
            threshold: aiWalletMoney(
              Number(
                critical
                  ? data.settings.critical_balance_usd
                  : data.settings.low_balance_usd,
              ) * 1_000_000,
            ),
          })}
        </p>
      )}
      {!balance && (
        <p className="text-sm text-gray-600 dark:text-gray-300">
          {t("initializeHelp")}
        </p>
      )}
      <AiWalletActions data={data} onSaved={onSaved} onReload={onReload} />
      <AiWalletHistory
        key={data.wallet_history.entries[0]?.id ?? "empty"}
        initial={data.wallet_history}
      />
      <p className="text-xs text-gray-500 dark:text-gray-400">
        {t("estimateHelp")}
      </p>
      {!!balance?.uncertain_microusd && (
        <p className="text-xs text-gray-500 dark:text-gray-400">
          {t("uncertain", {
            amount: aiWalletMoney(balance.uncertain_microusd),
          })}
        </p>
      )}
    </section>
  );
}
