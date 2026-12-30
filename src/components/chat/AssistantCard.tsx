import { useTranslation } from "react-i18next";
import { useState } from "react";
import { useAuth } from "@/hooks/useAuth";
import { apiRequest } from "@/services/apiClient";
import {
  workReportDraftKey,
  parseWorkReportDraftValue,
} from "@/services/workReportDraftStorage";
import { AiIcon, ArrowRightIcon, DocsIcon, TimeIcon } from "@/icons";
import {
  sourceScope,
  type Menu,
  type Query,
  type Row,
  type Topic,
} from "./assistant";

export const outline =
  "inline-flex min-h-11 items-center justify-center gap-1 rounded-lg border border-brand-200 px-3 py-2 text-sm font-medium text-brand-700 hover:bg-brand-50 disabled:opacity-50 dark:border-gray-600 dark:text-brand-200 dark:hover:bg-gray-800";
export const primary =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-kps-primary px-3 py-2 text-sm font-semibold text-white hover:bg-kps-primary-hover disabled:opacity-50";
const group =
  "rounded-2xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900";
const timeText = (date: string) => date.slice(11, 16);
function DraftNote({ date }: { date: string }) {
  const { currentUser } = useAuth();
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  const [draft] = useState(() => {
    if (!currentUser) return false;
    const context = { userId: String(currentUser.id), reportDate: date };
    try {
      const value = localStorage.getItem(workReportDraftKey(context));
      return parseWorkReportDraftValue(value, context).status === "found";
    } catch {
      return false;
    }
  });
  return <p className="text-xs">{t(draft ? "draft" : "local")}</p>;
}

function Feedback({ topic }: { topic: Topic }) {
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  const [state, setState] = useState<
    "ready" | "reason" | "sending" | "done" | "error"
  >("ready");
  async function submit(helpful: boolean, reason?: string) {
    setState("sending");
    try {
      await apiRequest("/api/assistant/feedback", {
        method: "POST",
        body: JSON.stringify({ topic, helpful, reason }),
      });
      setState("done");
    } catch {
      setState("error");
    }
  }
  return (
    <div className="flex flex-wrap items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
      {state === "reason" ? (
        <>
          <span>{t("ai.feedback")}</span>
          {["scope", "period", "data", "unclear", "skip"].map((reason) => (
            <button
              key={reason}
              className={outline}
              onClick={() =>
                submit(false, reason === "skip" ? undefined : reason)
              }
            >
              {t("ai.reason." + reason)}
            </button>
          ))}
        </>
      ) : state === "done" ? (
        t("thanks")
      ) : (
        <>
          <span>{t(state === "error" ? "feedbackFailed" : "helpful")}</span>
          {[true, false].map((value) => (
            <button
              key={String(value)}
              disabled={state === "sending"}
              className="min-h-11 min-w-11 font-semibold text-brand-700 underline dark:text-brand-200"
              onClick={() => (value ? submit(true) : setState("reason"))}
            >
              {t(value ? "yes" : "no")}
            </button>
          ))}
        </>
      )}
    </div>
  );
}
function Meter({ value, max }: { value: number; max: number }) {
  return max > 0 ? (
    <div
      aria-hidden="true"
      className="my-2 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
    >
      <div
        className="h-full rounded-full bg-emerald-600"
        style={{ width: Math.min(100, (100 * value) / max) + "%" }}
      />
    </div>
  ) : null;
}
type Props = {
  menu: Menu;
  query: Query;
  ask: (query: Query, full?: boolean, to?: string) => void;
  full: boolean;
  setFull: (full: boolean) => void;
  side?: boolean;
  expanded: boolean;
  assisted?: boolean;
  onDraft?: () => void;
  draftLabel?: string;
};

export default function AssistantCard({
  menu,
  query,
  ask,
  full,
  setFull,
  side = false,
  expanded,
  assisted,
  onDraft,
  draftLabel,
}: Props) {
  const { t, i18n } = useTranslation("common", { keyPrefix: "assistant" });
  const a = menu.result!;
  const { topic, days = 7, page = 1, window = "today" } = query;
  const rows = a.rows ?? [];
  const progress = topic === "progress";
  const history = topic === "history" || topic === "week";
  const scope = sourceScope(topic, menu);
  const title = progress
    ? t(menu.organization ? "breakdown" : "missing")
    : t("topic." + topic);
  const timestamp =
    menu.at.slice(0, 10).split("-").reverse().join("/") +
    " · " +
    timeText(menu.at);
  const currency = (amount: number) =>
    amount.toLocaleString("vi-VN", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 6,
    }) + " USD";
  const status = (s: string) =>
    t("state." + (i18n.exists("assistant.state." + s) ? s : "unknown"));
  function rowContent(row: Row) {
    return (
      <>
        {row.to && (
          <DocsIcon
            className="size-5 shrink-0 text-kps-primary dark:text-brand-300"
            aria-hidden
          />
        )}
        <div className="min-w-0 flex-1 text-start wrap-anywhere">
          <div className="flex items-start justify-between gap-2 font-semibold">
            <span>{row.label || t("other")}</span>
            {progress && row.detail && <span>{row.detail}</span>}
          </div>
          {progress && row.detail ? (
            <Meter
              value={Number(row.detail.split("/")[0])}
              max={Number(row.detail.split("/")[1])}
            />
          ) : (
            <span className="text-xs text-gray-600 dark:text-gray-300">
              {[row.detail, row.status && status(row.status)]
                .filter(Boolean)
                .join(" · ")}
            </span>
          )}
        </div>
        {row.to && (
          <ArrowRightIcon
            className="size-4 shrink-0 fill-current"
            aria-hidden
          />
        )}
      </>
    );
  }
  const list = (
    <div className={group + " divide-y divide-gray-200 dark:divide-gray-700"}>
      {rows
        .slice(0, full || side || progress || history ? rows.length : 3)
        .map((row, i) =>
          row.to ? (
            <button
              key={row.to}
              onClick={() => ask(query, full, row.to)}
              className="flex w-full items-center gap-3 px-3 py-3 hover:bg-brand-50 dark:hover:bg-gray-800"
            >
              {rowContent(row)}
            </button>
          ) : (
            <div key={i} className="flex items-center gap-2 p-3">
              {rowContent(row)}
            </div>
          ),
        )}
      {(full || side) && (a.pages ?? 1) > 1 && (
        <div className="flex flex-wrap items-center justify-between gap-1 p-2">
          <button
            className={outline}
            disabled={page === 1}
            onClick={() => ask({ ...query, page: page - 1 }, true)}
          >
            {t("prev")}
          </button>
          <span>
            {page}/{a.pages}
          </span>
          <button
            className={outline}
            disabled={page === a.pages}
            onClick={() => ask({ ...query, page: page + 1 }, true)}
          >
            {t("next")}
          </button>
        </div>
      )}
    </div>
  );
  if (side)
    return (
      <div className="space-y-4">
        <h2 className="text-xl font-bold">{title}</h2>
        <p className="text-sm text-gray-500 dark:text-gray-300">{timestamp}</p>
        {list}
        {progress && menu.organization && a.counts && (
          <div className="flex justify-between text-lg font-bold">
            {t("allGroups")}
            <span>
              {a.counts.submitted}/{a.counts.expected}
            </span>
          </div>
        )}
        {a.to && (
          <button className={outline} onClick={() => ask(query, full, a.to)}>
            {t("view")}
            <ArrowRightIcon className="size-4 fill-current" />
          </button>
        )}
      </div>
    );
  const counts = a.counts;
  return (
    <div className="space-y-3">
      <div className="ms-auto w-fit max-w-[92%] rounded-2xl rounded-ee-sm bg-kps-primary px-4 py-2 font-medium text-white">
        {t("topic." + topic)}
        {topic === "care" && " · " + t(window)}
      </div>
      {topic === "history" && (
        <div className="flex flex-wrap gap-2">
          {([1, 7, 30] as const).map((n) => (
            <button
              key={n}
              aria-pressed={days === n}
              className={days === n ? primary : outline}
              onClick={() => ask({ topic, days: n })}
            >
              {n === 1 ? t("day") : t("days", { n })}
            </button>
          ))}
        </div>
      )}
      {topic === "care" && (
        <div className="flex flex-wrap gap-2">
          {(["today", "upcoming"] as const).map((w) => (
            <button
              key={w}
              aria-pressed={window === w}
              className={window === w ? primary : outline}
              onClick={() => ask({ topic, window: w })}
            >
              {t(w)}
            </button>
          ))}
        </div>
      )}
      <div className="space-y-2 rounded-2xl bg-brand-50 p-4 leading-relaxed dark:bg-gray-800">
        <div className="flex flex-wrap items-center gap-2 text-xs font-semibold">
          <span className="inline-flex items-center gap-1 rounded-lg bg-brand-100 px-2 py-1 text-brand-800 dark:bg-gray-700 dark:text-brand-200">
            <DocsIcon aria-hidden className="size-4" />
            {t("ai.kps")}
          </span>
          {assisted && <span>{t("ai.assisted")}</span>}
        </div>
        {a.total !== undefined && (
          <p className="font-semibold">
            {t("total." + topic, {
              n: a.total,
              period: t(window).toLowerCase(),
            })}
          </p>
        )}
        {window === "upcoming" && (
          <p>
            {t("range")} {upcomingDates(menu.at)}
          </p>
        )}
        {progress &&
          (!a.working ? (
            <p>{t("noReport")}</p>
          ) : counts?.expected ? (
            <>
              <p>
                <strong className="me-2 text-3xl">
                  {counts.submitted}/{counts.expected}
                </strong>
                {t("saved")}
              </p>
              <Meter value={counts.submitted} max={counts.expected} />
              <div className="flex flex-wrap justify-between gap-1">
                <p>{t("remaining", { n: counts.missing })}</p>
                {a.cutoff && <p>{t("cutoff", { time: timeText(a.cutoff) })}</p>}
              </div>
            </>
          ) : (
            <p>{t("noPeople")}</p>
          ))}
        {a.cost !== undefined && (
          <>
            <p>{t("period")}</p>
            <p>{t("estimated")}</p>
            <strong className="text-2xl">{currency(a.cost)}</strong>
            <p>
              {t("reserved")} · {currency(a.reserved ?? 0)}
            </p>
            {!!a.missing && <p>{t("incomplete", { n: a.missing })}</p>}
          </>
        )}
        {a.state && (
          <>
            <p className="font-semibold">
              {a.state === "submitted_editable" && !a.editable
                ? t("savedOnly")
                : status(a.state)}
            </p>
            {a.cutoff && a.state !== "non_working_day" && (
              <p>{t("cutoff", { time: timeText(a.cutoff) })}</p>
            )}
            <DraftNote date={menu.at.slice(0, 10)} />
          </>
        )}
        {history && <p>{t(rows.length ? "latest" : "empty")}</p>}
        {topic === "help" && (
          <p className="font-semibold">{t("ai.guideChoice")}</p>
        )}
        {topic === "help" &&
          (["report", "today", "leads", "history", "help"] as Topic[])
            .filter((key) => menu.topics.includes(key))
            .map((key) => (
              <details key={key} className="py-1">
                <summary className="cursor-pointer font-medium">
                  {t("guide." + key + ".0")}
                </summary>
                <p className="py-2">{t("guide." + key + ".1")}</p>
                {key !== "help" && menu.topics.includes(key) && (
                  <button
                    className={outline}
                    onClick={() => ask({ topic: key })}
                  >
                    {t("topic." + key)}
                  </button>
                )}
              </details>
            ))}
      </div>
      {rows.length > 0 && !expanded && (
        <div>
          {progress ? (
            <details>
              <summary className="mb-2 cursor-pointer font-medium">
                {title}
              </summary>
              {list}
            </details>
          ) : (
            list
          )}
          {a.total !== undefined && (
            <button
              className={primary + " mt-3 w-full"}
              onClick={() =>
                full && page !== 1
                  ? ask({ topic, window: query.window })
                  : setFull(!full)
              }
            >
              {full ? t("collapse") : t("list", { n: a.total })}
            </button>
          )}
        </div>
      )}
      <div className="flex items-center gap-2 text-xs leading-5 text-gray-500 dark:text-gray-300">
        <TimeIcon aria-hidden className="size-4 shrink-0" />
        {[
          t("source." + topic),
          (scope === "department" && menu.department) || t("scope." + scope),
          timestamp,
        ].join(" · ")}
      </div>
      <div className="flex flex-wrap gap-2">
        {a.to && (
          <button className={primary} onClick={() => ask(query, full, a.to)}>
            {t(
              progress
                ? "dashboard"
                : topic === "costs"
                  ? "openCosts"
                  : a.to === "/reports/new"
                    ? "newReport"
                    : "openReport",
            )}
          </button>
        )}
        {onDraft && (
          <button className={outline} onClick={onDraft}>
            <AiIcon className="size-5" aria-hidden />
            {draftLabel}
          </button>
        )}
        <button className={outline} onClick={() => ask(query, full)}>
          {t("refresh")}
        </button>
      </div>
      <Feedback topic={topic} />
    </div>
  );
}

function upcomingDates(at: string) {
  const date = Date.parse(at.slice(0, 10) + "T00:00:00Z");
  if (!Number.isFinite(date)) return "";
  return [1, 7]
    .map((days) =>
      new Date(date + days * 86400000).toLocaleDateString("vi-VN", {
        timeZone: "UTC",
      }),
    )
    .join(" – ");
}
