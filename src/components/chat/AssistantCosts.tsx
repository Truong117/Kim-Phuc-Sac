import { useCallback, useEffect, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { apiRequest } from "@/services/apiClient";
import { useAuthorization } from "@/hooks/useAuthorization";
import { useAuth } from "@/hooks/useAuth";
import { outline } from "./AssistantCard";
import type { Menu } from "./assistant";

const usd = (value: number) =>
  value.toLocaleString("vi-VN", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 6,
  }) + " USD";

export default function AssistantCosts({ children }: { children: ReactNode }) {
  const { canNavigate, isAuthorizationLoading } = useAuthorization();
  const { currentUser: user } = useAuth();
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  const id =
    user && !isAuthorizationLoading && canNavigate("ai.assistant")
      ? [
          user.organization?.id,
          user.id,
          user.role?.name,
          user.department?.id,
        ].join("/")
      : null;
  const [snapshot, setSnapshot] = useState<{ menu: Menu; id: string }>();
  const [open, setOpen] = useState(false);
  const [refresh, setRefresh] = useState(0);
  const reload = useCallback(() => setRefresh((revision) => revision + 1), []);
  useEffect(() => {
    if (!id) return;
    const request = new AbortController();
    apiRequest<Menu>("/api/assistant", {
      signal: request.signal,
      cache: "no-store",
    })
      .then((menu) => {
        if (!request.signal.aborted)
          setSnapshot(
            menu.ai?.budget && menu.topics.includes("costs")
              ? { menu, id }
              : undefined,
          );
      })
      .catch(() => {
        if (!request.signal.aborted) setSnapshot(undefined);
      });
    const onFocus = () => {
      if (!document.hidden) reload();
    };
    document.addEventListener("visibilitychange", onFocus);
    return () => {
      request.abort();
      document.removeEventListener("visibilitychange", onFocus);
    };
  }, [id, refresh, reload]);
  const menu = snapshot?.id === id ? snapshot?.menu : undefined;
  const ai = menu?.ai;
  const budget = ai?.budget;
  if (!budget || !ai || !menu) return children;
  const { limit, spent, reserved, period, level } = budget;
  const percent = (v: number) =>
    limit > 0 ? Math.min(100, (100 * v) / limit) : 0;
  const usage = percent(spent + reserved);
  const fields = [
    ["spent", usd(spent)],
    ["reserved", usd(reserved)],
    ["limit", usd(limit)],
    ["remaining", usd(Math.max(0, limit - spent - reserved))],
  ];
  const status = [
    ["lookup", true],
    ["intent", ai.enabled && ai.intent !== false && ai.remaining > 0],
    ["draft", !!ai.drafts.length && ai.draftsRemaining > 0],
  ] as const;
  const group =
    "space-y-4 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900";
  return (
    <>
      <div className="mb-4 flex gap-4 border-b border-gray-200 text-sm font-semibold dark:border-gray-700">
        {[false, true].map((tab) => (
          <button
            key={String(tab)}
            aria-pressed={open === tab}
            className="min-h-11 px-3 aria-pressed:border-b-2 aria-pressed:border-kps-primary aria-pressed:text-kps-primary dark:aria-pressed:border-brand-300 dark:aria-pressed:text-brand-300"
            onClick={() => {
              setOpen(tab);
              if (tab) reload();
            }}
          >
            {t(tab ? "title" : "budget.overview")}
          </button>
        ))}
      </div>
      {open ? (
        <div className="space-y-5 pb-10 text-sm text-gray-900 kps-ai-theme dark:text-white">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p>
              {t("budget.period", {
                period,
                time: new Date(menu.at).toLocaleString("vi-VN", {
                  timeZone: "Asia/Ho_Chi_Minh",
                }),
              })}
            </p>
            <button className={outline} onClick={reload}>
              {t("refresh")}
            </button>
          </div>
          <section className={group}>
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-xl font-bold">{t("budget.name")}</h2>
              <span className="rounded-lg bg-gray-100 px-3 py-1 dark:bg-gray-800">
                {t("budget.note")}
              </span>
            </div>
            <div className="flex items-center gap-4">
              <strong className="text-3xl text-kps-primary dark:text-brand-200">
                {usage.toLocaleString("vi-VN", { maximumFractionDigits: 1 })}%
              </strong>
              <div
                aria-hidden
                className="flex h-5 flex-1 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
              >
                <div
                  className="bg-kps-primary"
                  style={{ width: percent(spent) + "%" }}
                />
                <div
                  className="bg-amber-400"
                  style={{ width: percent(reserved) + "%" }}
                />
              </div>
            </div>
            <dl className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              {fields.map(([name, value]) => (
                <div key={name}>
                  <dt>{t(name === "reserved" ? name : "budget." + name)}</dt>
                  <dd className="text-lg font-bold">{value}</dd>
                </div>
              ))}
            </dl>
            {level !== "normal" && (
              <p
                role="status"
                className="rounded-lg bg-amber-100 p-3 font-semibold text-amber-900"
              >
                {t("budget." + level)}
              </p>
            )}
          </section>
          <section className={group}>
            <h2 className="text-xl font-bold">{t("budget.status")}</h2>
            <p className="text-gray-500 dark:text-gray-300">
              {t("budget.user")}
            </p>
            <dl className="divide-y divide-gray-200 dark:divide-gray-700">
              {status.map(([key, enabled]) => (
                <div
                  key={key}
                  className="flex flex-wrap justify-between gap-2 py-3"
                >
                  <dt>{t("budget." + key)}</dt>
                  <dd
                    className={
                      enabled
                        ? "font-semibold text-green-700 dark:text-green-300"
                        : "font-semibold text-amber-800 dark:text-amber-200"
                    }
                  >
                    {t(enabled ? "budget.available" : "budget.inactive")}
                  </dd>
                </div>
              ))}
            </dl>
            <dl className="grid gap-4 sm:grid-cols-3">
              {[
                ["calls", budget.requests],
                ["errors", budget.errors],
                ["average", budget.avg_ms],
              ].map(([key, value]) => (
                <div key={key}>
                  <dt>{t("budget." + key)}</dt>
                  <dd className="text-xl font-bold">{value}</dd>
                </div>
              ))}
            </dl>
          </section>
        </div>
      ) : (
        children
      )}
    </>
  );
}
