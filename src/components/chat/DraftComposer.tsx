import { useCallback, useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { apiRequest, ApiServiceError } from "@/services/apiClient";
import { CheckCircleIcon, DocsIcon, PencilIcon } from "@/icons";
import {
  type DraftType,
  type Menu,
  type Query,
  type Row,
  sourceScope,
} from "./assistant";
import { outline, primary } from "./AssistantCard";

type Snapshot = { token: string; expires_at: string };
type Preview = Snapshot & { facts: string[] };
type Result = Snapshot & { lines: string[] };
type Phase = "prepare" | "generate" | "verify" | "extra";
type Props = {
  type: DraftType;
  menu: Menu;
  query: Query;
  requestId?: string;
  onClose: (
    status?: "changed" | "denied" | "quota" | "unverified" | "stopped",
  ) => void;
  setEdited: (edited: boolean) => void;
};

function rowId(row: Row, type: DraftType) {
  const match = (
    type === "tasks" ? /^\/tasks\/(\d+)$/ : /^\/customers\/(\d+)$/
  ).exec(row.to ?? "");
  return match ? Number(match[1]) : 0;
}

export default function DraftComposer({
  type,
  menu,
  query,
  requestId,
  onClose,
  setEdited,
}: Props) {
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  const controller = useRef<AbortController | null>(null);
  const nextId = useRef(requestId);
  const [cutoff, setCutoff] = useState(true);
  const [selected, setSelected] = useState<number[]>([]);
  const [tone, setTone] = useState<"formal" | "friendly">("formal");
  const [additional, setAdditional] = useState<Row[]>();
  const [preview, setPreview] = useState<Preview>();
  const [result, setResult] = useState<Result>();
  const [busy, setBusy] = useState<Phase>();
  const [notice, setNotice] = useState<string>();
  const [text, setText] = useState("");
  const [editing, setEditing] = useState(false);
  const heading = useRef<HTMLHeadingElement>(null);
  const rows = [...(menu.result?.rows ?? []), ...(additional ?? [])];
  const other = query.topic === "today" ? "overdue" : "today";
  const snapshot = result ?? preview;
  const modified = Boolean(result && result.lines.join("\n") !== text);
  useEffect(() => {
    heading.current?.focus();
    heading.current?.scrollIntoView({ block: "nearest" });
  }, [preview, result]);
  useEffect(() => {
    if (!snapshot) return;
    const remaining = Date.parse(snapshot.expires_at) - Date.now();
    const id = window.setTimeout(
      () => onClose("changed"),
      Math.max(0, remaining),
    );
    return () => clearTimeout(id);
  }, [snapshot, onClose]);
  useEffect(() => {
    if (!modified) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [modified]);
  const perform = useCallback(
    async (phase: Phase, action: (signal: AbortSignal) => Promise<void>) => {
      if (controller.current) return;
      const active = new AbortController();
      controller.current = active;
      setNotice(undefined);
      setBusy(phase);
      const timeout = window.setTimeout(
        () => active.abort("timeout"),
        phase === "generate" ? 45000 : 15000,
      );
      try {
        await action(active.signal);
      } catch (error) {
        if (controller.current !== active) return;
        const status = error instanceof ApiServiceError ? error.status : 0;
        if ([401, 403, 404, 419].includes(status)) onClose("denied");
        else if (status === 409 || phase === "verify") onClose("changed");
        else if (status === 429) onClose("quota");
        // Confirmation tickets are single use even if the service fails.
        else if (phase === "generate") onClose("unverified");
        else if (status === 422) setNotice("ineligible");
        else setNotice("failed");
      } finally {
        clearTimeout(timeout);
        if (controller.current === active) {
          controller.current = null;
          setBusy(undefined);
        }
      }
    },
    [onClose],
  );
  const prepare = useCallback(
    (payload: object) =>
      perform("prepare", async (signal) => {
        const data = await apiRequest<Preview>("/api/assistant/preview", {
          method: "POST",
          signal,
          cache: "no-store",
          body: JSON.stringify(payload),
        });
        if (
          !Array.isArray(data.facts) ||
          !data.facts.length ||
          !data.token ||
          !Number.isFinite(Date.parse(data.expires_at))
        )
          throw new Error();
        if (!signal.aborted) setPreview(data);
      }),
    [perform],
  );
  useEffect(() => {
    // Debounce switching the optional cutoff, including the initial strict-mode remount.
    const task =
      type === "meeting"
        ? window.setTimeout(() => void prepare({ type, cutoff }), 100)
        : undefined;
    return () => {
      clearTimeout(task);
      controller.current?.abort();
      controller.current = null;
    };
  }, [type, cutoff, prepare]);
  const check = useCallback(
    (token: string, signal: AbortSignal) =>
      apiRequest<void>("/api/assistant/verify", {
        method: "POST",
        signal,
        cache: "no-store",
        body: JSON.stringify({ token }),
      }),
    [],
  );
  useEffect(() => {
    function checkAgain() {
      if (document.hidden || !result || controller.current) return;
      void perform("verify", (signal) => check(result.token, signal));
    }
    document.addEventListener("visibilitychange", checkAgain);
    return () => document.removeEventListener("visibilitychange", checkAgain);
  }, [check, perform, result]);

  const moreTasks = () =>
    perform("extra", async (signal) => {
      const data = await apiRequest<Menu>("/api/assistant?topic=" + other, {
        signal,
        cache: "no-store",
      });
      if (!data.ai?.drafts.includes("tasks")) throw new ApiServiceError(403);
      if (!signal.aborted) setAdditional(data.result?.rows ?? []);
    });
  function previewSelection() {
    if (!selected.length) return;
    return prepare(
      type === "tasks"
        ? { type, tasks: selected }
        : {
            type,
            tone,
            customer: selected[0],
            window: query.window ?? "today",
          },
    );
  }
  function generate() {
    if (!preview || result || busy) return;
    return perform("generate", async (signal) => {
      const id = nextId.current ?? crypto.randomUUID();
      nextId.current = undefined;
      const data = await apiRequest<Result>("/api/assistant/draft", {
        method: "POST",
        cache: "no-store",
        signal,
        body: JSON.stringify({
          consent: true,
          token: preview.token,
          requestId: id,
        }),
      });
      if (signal.aborted) return;
      if (
        !data.token ||
        !Array.isArray(data.lines) ||
        !data.lines.length ||
        !Number.isFinite(Date.parse(data.expires_at))
      )
        throw new Error();
      setResult(data);
      setText(data.lines.join("\n"));
    });
  }
  function copy() {
    if (!result || !text.trim() || busy) return;
    return perform("verify", async (signal) => {
      await check(result.token, signal);
      if (signal.aborted) return;
      try {
        await navigator.clipboard.writeText(text);
        if (!signal.aborted) setNotice("copied");
      } catch {
        if (!signal.aborted) setNotice("manual");
      }
    });
  }
  function regenerate() {
    if (!window.confirm(t("ai.regenerateConfirm"))) return;
    setEdited(false);
    setEditing(false);
    setResult(undefined);
    setPreview(undefined);
    setText("");
    if (type === "meeting") void prepare({ type, cutoff });
    else void previewSelection();
  }
  function close() {
    if (modified && !window.confirm(t("ai.discardConfirm"))) return;
    controller.current?.abort();
    onClose();
  }
  function stop() {
    controller.current?.abort();
    controller.current = null;
    setBusy(undefined);
    onClose("stopped");
  }
  const muted = "text-sm text-gray-600 dark:text-gray-300";
  const title =
    type === "meeting" || preview ? "ai.preview" : "ai.select." + type;
  return (
    <div className="space-y-4">
      <h2
        ref={heading}
        className="text-xl font-bold outline-none"
        tabIndex={-1}
      >
        {t(result ? "ai.name." + type : title)}
      </h2>
      <div className="flex flex-wrap gap-2 text-sm font-semibold">
        {result && (
          <span className="rounded-lg bg-amber-100 px-3 py-1 text-amber-900">
            {t("ai.unsaved")}
          </span>
        )}
        <span className="inline-flex items-center gap-1 rounded-lg bg-brand-50 px-3 py-1 text-brand-800 dark:bg-gray-800 dark:text-brand-200">
          <DocsIcon aria-hidden className="size-4" />
          {t(result ? "ai.written" : "ai.name." + type)}
        </span>
        {modified && <span className="py-1">{t("ai.edited")}</span>}
      </div>
      {result ? (
        <>
          {editing ? (
            <textarea
              className="min-h-44 w-full rounded-xl border border-brand-300 bg-transparent p-3 text-base"
              aria-label={t("ai.edit")}
              value={text}
              maxLength={3000}
              disabled={!!busy}
              onChange={(e) => {
                setText(e.target.value);
                setEdited(result.lines.join("\n") !== e.target.value);
                setNotice(undefined);
              }}
            />
          ) : (
            <div className="space-y-2 rounded-2xl bg-brand-50 p-4 text-base leading-relaxed font-medium wrap-anywhere dark:bg-gray-800">
              {text.split("\n").map((line, i) => (
                <p key={i} className="whitespace-pre-wrap">
                  {line}
                </p>
              ))}
            </div>
          )}
          {type === "reminder" && <p className={muted}>{t("ai.fill")}</p>}
          <details className="space-y-2">
            <summary className="cursor-pointer py-2 font-semibold text-brand-700 underline dark:text-brand-200">
              {t("ai.compare")}
            </summary>
            {preview?.facts.map((fact, i) => (
              <p key={i}>{fact}</p>
            ))}
            {type !== "meeting" &&
              rows
                .filter((row) => selected.includes(rowId(row, type)))
                .map((row) => (
                  <p key={row.to} className="wrap-anywhere">
                    {row.label} · {row.detail}
                  </p>
                ))}
          </details>
        </>
      ) : (
        <>
          {!preview && type !== "meeting" && (
            <>
              <fieldset
                disabled={!!busy}
                className="divide-y divide-gray-200 rounded-xl border border-gray-200 px-3 dark:divide-gray-700 dark:border-gray-700"
              >
                <legend className="text-sm font-semibold">
                  {t("ai.local")}
                </legend>
                {rows.map((row) => {
                  const id = rowId(row, type);
                  if (!id) return null;
                  const checked = selected.includes(id);
                  return (
                    <label
                      key={row.to}
                      className="flex min-h-11 cursor-pointer items-center gap-3 py-2"
                    >
                      <input
                        type={type === "tasks" ? "checkbox" : "radio"}
                        checked={checked}
                        name="draft-selection"
                        className="size-5 shrink-0 accent-kps-primary"
                        disabled={
                          type === "tasks" && !checked && selected.length >= 15
                        }
                        onChange={() =>
                          setSelected(
                            type === "reminder"
                              ? [id]
                              : checked
                                ? selected.filter((x) => x !== id)
                                : [...selected, id],
                          )
                        }
                      />
                      <span className="min-w-0 wrap-anywhere">
                        {row.label} <small>{row.detail}</small>
                      </span>
                    </label>
                  );
                })}
              </fieldset>
              {type === "tasks" ? (
                <>
                  <p className={muted}>{t("ai.tasksHelp")}</p>
                  {menu.topics.includes(other) &&
                    (!additional ? (
                      <button
                        className={outline}
                        disabled={!!busy}
                        onClick={moreTasks}
                      >
                        {t("topic." + other)}
                      </button>
                    ) : (
                      !additional.length && <p>{t("ai.noMore")}</p>
                    ))}
                </>
              ) : (
                <fieldset disabled={!!busy}>
                  <legend className="font-medium">{t("ai.tone")}</legend>
                  {(["formal", "friendly"] as const).map((style) => (
                    <label
                      key={style}
                      className="me-4 inline-flex min-h-11 cursor-pointer items-center gap-2"
                    >
                      <input
                        type="radio"
                        name="tone"
                        className="size-4 accent-kps-primary"
                        checked={tone === style}
                        onChange={() => setTone(style)}
                      />
                      {t("ai." + style)}
                    </label>
                  ))}
                </fieldset>
              )}
            </>
          )}
          {preview && (
            <div className="overflow-hidden rounded-xl border border-gray-200 dark:border-gray-700">
              <h3 className="bg-brand-50 px-3 py-2 text-base font-bold dark:bg-gray-800">
                {t("ai.shared")}
              </h3>
              <ul className="divide-y divide-gray-200 px-3 dark:divide-gray-700">
                {preview.facts.map((fact, index) => (
                  <li
                    key={index}
                    className="flex min-h-11 items-center gap-2 py-2 font-medium wrap-anywhere"
                  >
                    <CheckCircleIcon
                      aria-hidden
                      className="size-5 shrink-0 text-emerald-600"
                    />
                    {fact}
                  </li>
                ))}
              </ul>
              {type === "meeting" && (
                <label className="flex min-h-11 cursor-pointer items-center gap-2 px-3">
                  <input
                    type="checkbox"
                    checked={cutoff}
                    className="size-5 accent-kps-primary"
                    disabled={!!busy}
                    onChange={() => {
                      setPreview(undefined);
                      setCutoff(!cutoff);
                    }}
                  />
                  {t("ai.includeCutoff")}
                </label>
              )}
            </div>
          )}
          <p className="rounded-xl bg-gray-50 p-3 font-medium dark:bg-gray-800">
            {t("ai.kept." + type)}
          </p>
        </>
      )}
      <p className={muted}>
        {[
          t("source." + query.topic),
          t("scope." + sourceScope(query.topic, menu)),
          menu.at.slice(11, 16),
        ].join(" · ")}
      </p>
      {busy && <p role="status">{t("ai." + busy)}</p>}
      {notice && (
        <p role="status" className="font-medium">
          {t("ai." + notice)}
        </p>
      )}
      <div className="sticky bottom-0 flex flex-wrap gap-2 bg-white py-2 dark:bg-gray-900">
        {busy === "generate" ? (
          <button className={outline} onClick={stop}>
            {t("ai.stop")}
          </button>
        ) : result ? (
          <>
            <button
              className={primary}
              disabled={!!busy || !text.trim()}
              onClick={copy}
            >
              {t("ai.copy")}
            </button>
            <button
              className={outline}
              disabled={!!busy}
              onClick={() => setEditing(!editing)}
            >
              <PencilIcon aria-hidden className="size-4" />
              {t(editing ? "ai.done" : "ai.edit")}
            </button>
            <button className={outline} disabled={!!busy} onClick={regenerate}>
              {t("ai.again")}
            </button>
          </>
        ) : preview ? (
          <>
            <button className={primary} disabled={!!busy} onClick={generate}>
              {t("ai.create")}
            </button>
            {type !== "meeting" && (
              <button
                className={outline}
                disabled={!!busy}
                onClick={() => setPreview(undefined)}
              >
                {t("ai.reselect")}
              </button>
            )}
          </>
        ) : (
          type !== "meeting" && (
            <button
              className={primary}
              disabled={!!busy || !selected.length}
              onClick={previewSelection}
            >
              {t("ai.see")}
            </button>
          )
        )}
        {busy !== "generate" && (
          <button className={outline} onClick={close}>
            {t(result ? "ai.discard" : "ai.cancel")}
          </button>
        )}
      </div>
    </div>
  );
}
