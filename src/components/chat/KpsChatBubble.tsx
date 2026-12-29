import {
  useCallback,
  useEffect,
  useRef,
  useState,
  useSyncExternalStore,
} from "react";
import { useLocation, useNavigate } from "react-router";
import { useTranslation } from "react-i18next";
import {
  ArrowRightIcon,
  ChatIcon,
  CloseIcon,
  PlusIcon,
  GridIcon,
  CheckCircleIcon,
  CalenderIcon,
  DocsIcon,
} from "@/icons";
import { useSidebar } from "@/context/SidebarContext";
import { useAuth } from "@/hooks/useAuth";
import { websiteLeadsEnabled } from "@/services/websiteLeadService";
import { useAuthorization } from "@/hooks/useAuthorization";
import { apiRequest, ApiServiceError } from "@/services/apiClient";
import {
  matchPilot,
  draftType,
  canStart,
  sourceScope,
  suggestions,
  type Menu,
  type Topic,
  type Query,
  type Intent,
  type DraftType,
} from "./assistant";
import AssistantCard, { outline, primary } from "./AssistantCard";
import DraftComposer from "./DraftComposer";

const idleMs = 15 * 60 * 1000;
const desktopQuery = "(min-width: 1200px)";
function subscribeWidth(listener: () => void) {
  const media = window.matchMedia(desktopQuery);
  media.addEventListener("change", listener);
  return () => media.removeEventListener("change", listener);
}
const isWide = () => window.matchMedia(desktopQuery).matches;
type Draft = { type: DraftType; requestId?: string };
type Details = {
  draft?: Draft;
  assisted?: boolean;
  index?: number;
  rows?: boolean;
};
type Notice =
  | "changed"
  | "denied"
  | "quota"
  | "unavailable"
  | "expired"
  | "ineligible"
  | "unverified"
  | "stopped";

export default function KpsChatBubble() {
  const { currentUser: user } = useAuth();
  const { canNavigate, isAuthorizationLoading } = useAuthorization();
  if (!user || isAuthorizationLoading || !canNavigate("ai.assistant"))
    return null;
  return (
    <Session
      key={[
        user.organization?.id,
        user.id,
        user.department?.id,
        user.role?.name,
      ].join("/")}
      role={user.role?.name}
    />
  );
}

function Session({ role }: { role?: string }) {
  const { t } = useTranslation("common", { keyPrefix: "assistant" });
  const { pathname, search, key } = useLocation();
  const navigate = useNavigate();
  const wide = useSyncExternalStore(subscribeWidth, isWide, () => false);
  const expanded = pathname.replace(/\/$/, "") === "/ai/assistant";
  const { isMobileOpen } = useSidebar();
  const [floating, setFloating] = useState<string>();
  const visible = expanded || floating === key;
  const [menu, setMenu] = useState<Menu>();
  const [full, setFull] = useState(false);
  const [all, setAll] = useState(false);
  const [hint, setHint] = useState<Intent>();
  const [consent, setConsent] = useState(false);
  const [explain, setExplain] = useState(false);
  const [assisted, setAssisted] = useState(false);
  const [draft, setDraft] = useState<Draft>();
  const [notice, setNotice] = useState<Notice>();
  const [thinking, setThinking] = useState(false);
  const dirtyDraft = useRef(false);
  const activity = useRef(0);
  const drafting = useRef(false);
  const [input, setInput] = useState("");
  const [error, setError] = useState<"failed" | "denied" | "changed">();
  const [busy, setBusy] = useState(false);
  const [query, setQuery] = useState<Query>();
  const last = useRef<Query | undefined>(undefined);
  const request = useRef<AbortController | null>(null);
  const launcher = useRef<HTMLButtonElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLDivElement>(null);
  const dirty = useRef(false);
  const previous = useRef<string | undefined>(undefined);

  const load = useCallback(
    async (
      next?: Query,
      showList = false,
      to?: string,
      details: Details = {},
    ) => {
      drafting.current = false;
      dirtyDraft.current = false;
      setDraft(undefined);
      setAssisted(!!details.assisted);
      setThinking(false);
      setExplain(false);
      request.current?.abort();
      const control = new AbortController();
      request.current = control;
      last.current = next;
      setQuery(next);
      setBusy(true);
      setMenu(undefined);
      setError(undefined);
      setHint(undefined);
      setAll(false);
      setFull(showList);
      body.current?.scrollTo(0, 0);
      const params = new URLSearchParams();
      if (next)
        for (const [k, v] of Object.entries(next))
          if (v !== undefined) params.set(k, String(v));
      const timeout = window.setTimeout(() => control.abort("timeout"), 15000);
      try {
        const data = await apiRequest<Menu>(
          "/api/assistant" + (next ? "?" + params : ""),
          { signal: control.signal, cache: "no-store" },
        );
        if (control.signal.aborted) return;
        if (!Array.isArray(data.topics) || (next && !data.result))
          throw new Error();
        if (!websiteLeadsEnabled)
          data.topics = data.topics.filter(
            (topic) => topic !== "leads" && topic !== "unassigned",
          );
        if (next && !data.topics.includes(next.topic))
          throw new ApiServiceError(403);
        if (!data.ai) setConsent(false);
        setMenu(data);
        if (details.rows) setHint({ hint: "rows" });
        if (
          details.draft &&
          next &&
          details.draft.type === draftType(next.topic)
        ) {
          if (canStart(data, next.topic)) {
            drafting.current = true;
            setDraft(details.draft);
          } else setNotice("ineligible");
        }
        if (to) {
          if (
            details.index !== undefined
              ? data.result?.rows?.[details.index]?.to !== to
              : data.result?.to !== to &&
                !data.result?.rows?.some((row) => row.to === to)
          ) {
            setError("changed");
            return;
          }
          if (dirty.current) {
            window.open(to, "_blank", "noopener,noreferrer");
            return;
          }
          navigate(to);
        }
      } catch (e) {
        if (control.signal.aborted && control.signal.reason !== "timeout")
          return;
        const denied =
          e instanceof ApiServiceError &&
          [401, 403, 404, 419].includes(e.status);
        if (denied) {
          setConsent(false);
          last.current = undefined;
          setQuery(undefined);
          setInput("");
        }
        setError(denied ? "denied" : "failed");
      } finally {
        clearTimeout(timeout);
        if (request.current === control) setBusy(false);
      }
    },
    [navigate],
  );
  const endDraft = useCallback(
    (status?: Notice) => {
      if (status === "denied") setConsent(false);
      setNotice(status);
      void load(status === "denied" ? undefined : last.current);
    },
    [load],
  );
  const expire = useCallback(() => {
    activity.current = 0;
    setConsent(false);
    setInput("");
    setNotice("expired");
    void load();
  }, [load]);
  useEffect(() => {
    if (!visible) return;
    let timer: number;
    const track = () => {
      activity.current = Date.now();
      clearTimeout(timer);
      timer = window.setTimeout(expire, idleMs);
    };
    const el = panel.current;
    const events = ["pointerdown", "input", "keydown", "wheel"];
    events.forEach((event) => el?.addEventListener(event, track));
    if (!activity.current) track();
    else
      timer = window.setTimeout(
        expire,
        Math.max(1, idleMs - (Date.now() - activity.current)),
      );
    return () => {
      clearTimeout(timer);
      events.forEach((event) => el?.removeEventListener(event, track));
    };
  }, [visible, expire, isMobileOpen]);
  useEffect(() => {
    dirty.current = false;
    function watch(event: Event) {
      if (
        event.target instanceof Element &&
        !panel.current?.contains(event.target)
      )
        dirty.current = true;
    }
    document.addEventListener("input", watch);
    return () => document.removeEventListener("input", watch);
  }, [key]);
  useEffect(() => {
    if (!visible) return;
    const refresh = () => {
      if (activity.current && Date.now() - activity.current >= idleMs) expire();
      else if (!drafting.current) void load(last.current);
    };
    refresh();
    function focusBack() {
      if (!document.hidden) refresh();
    }
    document.addEventListener("visibilitychange", focusBack);
    return () => {
      request.current?.abort();
      drafting.current = false;
      dirtyDraft.current = false;
      document.removeEventListener("visibilitychange", focusBack);
    };
  }, [visible, load, key, expire]);
  const close = useCallback(() => {
    if (dirtyDraft.current && !window.confirm(t("ai.discardConfirm"))) return;
    if (drafting.current) {
      dirtyDraft.current = false;
      drafting.current = false;
      setDraft(undefined);
    }
    setExplain(false);
    setInput("");
    if (expanded) {
      if (previous.current) {
        previous.current = undefined;
        navigate(-1);
      } else navigate("/");
    } else {
      setFloating(undefined);
      requestAnimationFrame(() => launcher.current?.focus());
    }
  }, [expanded, navigate, t]);
  useEffect(() => {
    if (!visible || isMobileOpen) return;
    panel.current?.focus();
    const small = !expanded && window.matchMedia("(max-width: 767px)").matches;
    const old = document.body.style.overflow;
    if (small) document.body.style.overflow = "hidden";
    function keys(event: KeyboardEvent) {
      if (event.key === "Escape" && !expanded) {
        event.preventDefault();
        close();
      }
      if (small && event.key === "Tab") {
        const items = panel.current?.querySelectorAll<HTMLElement>(
          "button:enabled,input:enabled,textarea:enabled,summary",
        );
        if (!items?.length) return;
        const first = items[0],
          end = items[items.length - 1];
        if (
          event.shiftKey &&
          (document.activeElement === first ||
            document.activeElement === panel.current)
        ) {
          event.preventDefault();
          end.focus();
        } else if (!event.shiftKey && document.activeElement === end) {
          event.preventDefault();
          first.focus();
        }
      }
    }
    document.addEventListener("keydown", keys);
    return () => {
      document.removeEventListener("keydown", keys);
      if (small) document.body.style.overflow = old;
    };
  }, [visible, expanded, isMobileOpen, close]);

  if (isMobileOpen && !expanded) return null;
  const editRoute = /^\/(reports|tasks|weekly-plans)\//.test(pathname);
  if (!visible)
    return (
      <button
        ref={launcher}
        type="button"
        aria-label={t("open")}
        onClick={() => setFloating(key)}
        className={
          "fixed end-4 z-40 flex size-14 items-center justify-center rounded-full bg-kps-primary text-white shadow-lg ring-4 ring-white/70 hover:bg-kps-primary-hover sm:end-6 dark:ring-gray-900/70 [body:has([aria-modal=true])_&]:hidden [body:has(dialog[open])_&]:hidden " +
          (editRoute ? "bottom-24" : "bottom-5 sm:bottom-6")
        }
      >
        <ChatIcon className="size-7" aria-hidden />
      </button>
    );

  const reset = () => {
    if (dirtyDraft.current && !window.confirm(t("ai.discardConfirm"))) return;
    setNotice(undefined);
    setInput("");
    void load();
  };
  const active = consent && !!menu?.ai;
  const allowedAi =
    menu?.ai &&
    ((menu.ai.enabled && menu.ai.intent !== false) ||
      !!menu.ai.drafts.length) &&
    menu.ai.remaining > 0;
  function toggle() {
    if (active) {
      if (dirtyDraft.current && !window.confirm(t("ai.discardConfirm"))) return;
      setConsent(false);
      setInput("");
      setNotice(undefined);
      void load();
    } else {
      setExplain(true);
      setInput("");
      body.current?.scrollTo(0, 0);
    }
  }
  function dispatch(match: Intent, requestId?: string) {
    setInput("");
    if (match.query && menu?.topics.includes(match.query.topic)) {
      const to =
        match.index === undefined
          ? undefined
          : menu.result?.rows?.[match.index]?.to;
      if (match.index !== undefined && !to) {
        setNotice("changed");
        return;
      }
      const info: Details = {
        index: match.index,
        assisted: match.assisted,
        rows: match.hint === "rows",
        draft:
          active && match.draft ? { type: match.draft, requestId } : undefined,
      };
      void load(match.query, info.rows, to, info);
    } else {
      setHint(match.hint ? match : { hint: "restricted" });
      setAssisted(!!match.assisted);
      setError(undefined);
      setQuery(undefined);
      last.current = undefined;
      setAll(false);
      body.current?.scrollTo(0, 0);
    }
  }
  async function submit() {
    if (!input.trim() || !menu || busy || draft || explain) return;
    setNotice(undefined);
    const local = matchPilot(
      input,
      active ? menu : { ...menu, ai: undefined },
      query,
    );
    if (local) {
      dispatch(local);
      return;
    }
    if (
      !active ||
      !menu.ai?.enabled ||
      menu.ai.intent === false ||
      menu.ai.remaining <= 0
    ) {
      dispatch({ hint: active ? "paused" : "unsupported" });
      return;
    }
    const control = new AbortController();
    request.current?.abort();
    request.current = control;
    setBusy(true);
    setThinking(true);
    setInput("");
    body.current?.scrollTo(0, 0);
    const timeout = window.setTimeout(() => control.abort("timeout"), 20000);
    try {
      const requestId = crypto.randomUUID();
      const answer = await apiRequest<Intent>("/api/assistant/intent", {
        method: "POST",
        cache: "no-store",
        signal: control.signal,
        body: JSON.stringify({
          question: input.trim(),
          requestId,
          consent: true,
          previous: query,
        }),
      });
      if (!control.signal.aborted) dispatch(answer, requestId);
    } catch (e) {
      if (control.signal.aborted && control.signal.reason !== "timeout") return;
      const status = e instanceof ApiServiceError ? e.status : 0;
      if ([401, 403, 404, 419].includes(status)) endDraft("denied");
      else if (status === 422) dispatch({ hint: "private" });
      else
        endDraft(
          status === 429 ? "quota" : status === 409 ? "changed" : "unavailable",
        );
    } finally {
      clearTimeout(timeout);
      if (request.current === control) {
        setBusy(false);
        setThinking(false);
      }
    }
  }
  function select(topic: Topic) {
    setNotice(undefined);
    setInput("");
    if (!all && active && hint?.hint === "selectDraft") {
      if (topic === "care") {
        setHint({ hint: "window", choices: ["care"], draft: "reminder" });
        return;
      }
      const type = draftType(topic);
      if (type) void load({ topic }, false, undefined, { draft: { type } });
    } else void load({ topic });
  }
  const options = menu ? suggestions(pathname, menu, hint?.choices) : [];
  const chips = (items: Topic[]) => (
    <div className="flex flex-wrap gap-2">
      {items.map((topic) => (
        <button
          key={topic}
          className={
            outline +
            (hint?.hint === "ambiguous" && !all
              ? " w-full !justify-start gap-3 text-start"
              : " text-start")
          }
          onClick={() => select(topic)}
        >
          {hint?.hint === "ambiguous" &&
          !all &&
          ["leads", "care"].includes(topic) ? (
            <>
              {topic === "care" ? (
                <CalenderIcon aria-hidden className="size-6" />
              ) : (
                <DocsIcon aria-hidden className="size-6" />
              )}
              <span>
                <strong className="block">
                  {t(topic === "care" ? "ai.schedule" : "topic.leads")}
                </strong>
                <span className="text-xs text-gray-500 dark:text-gray-300">
                  {t("ai.mode." + topic)}
                </span>
              </span>
              <ArrowRightIcon
                aria-hidden
                className="ms-auto size-4 fill-current"
              />
            </>
          ) : (
            t("topic." + topic)
          )}
        </button>
      ))}
    </div>
  );
  const card =
    menu?.result && query
      ? { menu, query, full, setFull, expanded: expanded && wide }
      : undefined;
  const type = card && draftType(card.query.topic);
  const toggleButton =
    menu?.ai && (active || allowedAi) && !explain ? (
      <button
        type="button"
        role="switch"
        aria-checked={active}
        onClick={toggle}
        className="inline-flex min-h-11 shrink-0 items-center gap-2 text-sm font-semibold"
      >
        {t("ai.toggle")}
        <span
          aria-hidden
          className={
            "flex h-6 w-11 items-center rounded-full p-0.5 " +
            (active ? "justify-end bg-emerald-600" : "bg-gray-400")
          }
        >
          <span className="size-5 rounded-full bg-white shadow-sm" />
        </span>
      </button>
    ) : null;
  const composing = !!draft && active && !!card;
  const placeholder = card ? t("ai.follow") : t("ready");
  const container =
    "rounded-2xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900";
  const height = "min-h-[24rem] h-[calc(100dvh-13rem)]";
  return (
    <div
      ref={panel}
      tabIndex={-1}
      role={expanded ? "region" : "dialog"}
      aria-label={t("title")}
      className={
        "text-sm text-gray-900 kps-ai-theme outline-none dark:text-white " +
        (expanded
          ? "min-w-0"
          : "fixed inset-0 z-[1000000] flex flex-col overflow-hidden bg-white shadow-2xl md:inset-auto md:end-6 md:bottom-6 md:z-[100000] md:h-[min(700px,calc(100dvh-7rem))] md:w-[424px] md:rounded-2xl md:border md:border-gray-200 dark:border-gray-700 dark:bg-gray-900")
      }
    >
      {expanded ? (
        <header className="mb-4 flex flex-wrap items-center gap-2">
          <h1 className="text-2xl font-bold">{t("title")}</h1>
          <span className="rounded-md bg-gray-100 px-2 py-1 text-xs dark:bg-gray-800">
            {t("ai.version")}
          </span>
          <div className="ms-auto">{toggleButton}</div>
          <button className={outline} onClick={reset}>
            <PlusIcon className="size-4" />
            {t("new")}
          </button>
          <button className={outline} onClick={close}>
            {t("back")}
          </button>
        </header>
      ) : (
        <header className="flex items-center gap-2 bg-gradient-to-r from-brand-800 to-kps-primary px-4 py-3 text-white">
          <ChatIcon className="size-7" aria-hidden />
          <div className="me-auto">
            <h2 className="text-lg font-bold">{t("title")}</h2>
            <p className="text-xs">{role || t("readOnly")}</p>
          </div>
          <button
            className="p-3"
            aria-label={t("new")}
            title={t("new")}
            onClick={reset}
          >
            <PlusIcon className="size-5" />
          </button>
          {!composing && (
            <button
              className="p-3"
              aria-label={t("expand")}
              title={t("expand")}
              onClick={() => {
                if (dirty.current && !window.confirm(t("confirm"))) return;
                previous.current = pathname + search;
                navigate("/ai/assistant");
              }}
            >
              <GridIcon className="size-5" />
            </button>
          )}
          <button className="p-3" aria-label={t("close")} onClick={close}>
            <CloseIcon className="size-5" />
          </button>
        </header>
      )}
      <div
        className={
          expanded
            ? "grid min-w-0 gap-4 min-[1200px]:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]"
            : "flex min-h-0 flex-1"
        }
      >
        <section
          className={
            "flex min-w-0 flex-1 flex-col overflow-hidden " +
            (expanded ? container + " " + height : "")
          }
        >
          <div className="flex min-h-10 items-center justify-between gap-2 border-b border-gray-100 bg-gray-50 px-4 text-xs text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
            <span className="truncate">
              {query && menu
                ? [
                    t("source." + query.topic),
                    (sourceScope(query.topic, menu) === "department" &&
                      menu.department) ||
                      t("scope." + sourceScope(query.topic, menu)),
                  ].join(" · ")
                : role || t("role")}
            </span>
            {!expanded && toggleButton}
            {menu && !composing && !explain && !thinking && (
              <button
                className="min-h-11 shrink-0 py-2 font-semibold text-brand-700 dark:text-brand-200"
                onClick={() => {
                  setAll(!all);
                  body.current?.scrollTo(0, 0);
                }}
              >
                {t(all ? "return" : "all")}
              </button>
            )}
          </div>
          <div
            ref={body}
            className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain p-4 md:p-5"
            aria-live="polite"
            aria-busy={busy}
          >
            {busy && (
              <p role="status">{t(thinking ? "ai.thinking" : "loading")}</p>
            )}
            {thinking && (
              <button
                className={outline}
                onClick={() => {
                  request.current?.abort();
                  endDraft("stopped");
                }}
              >
                {t("ai.stop")}
              </button>
            )}
            {!notice &&
              active &&
              !allowedAi &&
              !composing &&
              !explain &&
              !!menu?.ai?.remaining && (
                <p
                  role="status"
                  className="rounded-xl bg-amber-50 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-200"
                >
                  {t("ai.unavailable")}
                </p>
              )}
            {notice && !composing && !explain && (
              <p
                role="status"
                className="rounded-xl bg-amber-50 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-200"
              >
                {t("ai." + notice)}
              </p>
            )}
            {error && (
              <div role="alert" className="space-y-3">
                <p>{t(error)}</p>
                {error !== "changed" && (
                  <button
                    className={outline}
                    onClick={() => load(last.current, full)}
                  >
                    {t("retry")}
                  </button>
                )}
              </div>
            )}
            {menu &&
              !thinking &&
              (explain ? (
                <div className="mx-auto max-w-sm space-y-4 py-2 text-center">
                  <CheckCircleIcon
                    aria-hidden
                    className="mx-auto size-16 text-kps-primary dark:text-brand-300"
                  />
                  <h2 className="text-2xl font-bold">{t("ai.consentTitle")}</h2>
                  <p className="text-base leading-relaxed">{t("ai.consent")}</p>
                  <p className="rounded-xl bg-brand-50 p-4 font-semibold dark:bg-gray-800">
                    {t("ai.notice")}
                  </p>
                  <p className="text-sm text-gray-600 dark:text-gray-300">
                    {t("privacy")}
                  </p>
                  <div className="space-y-2">
                    <button
                      className={primary + " w-full"}
                      onClick={() => {
                        setConsent(true);
                        setExplain(false);
                        setNotice(undefined);
                      }}
                    >
                      {t("ai.optIn")}
                    </button>
                    <button
                      className={outline + " w-full"}
                      onClick={() => setExplain(false)}
                    >
                      {t("ai.optOut")}
                    </button>
                  </div>
                </div>
              ) : composing && draft && card ? (
                <DraftComposer
                  {...draft}
                  query={card.query}
                  menu={menu}
                  onClose={endDraft}
                  setEdited={(value) => {
                    dirtyDraft.current = value;
                  }}
                />
              ) : all ? (
                chips(menu.topics)
              ) : card ? (
                <>
                  {hint?.hint === "rows" && <p>{t("hint.rows")}</p>}
                  <AssistantCard
                    {...card}
                    ask={load}
                    assisted={assisted}
                    draftLabel={type ? t("ai.action." + type) : undefined}
                    onDraft={
                      active && type && canStart(menu, card.query.topic)
                        ? () => {
                            drafting.current = true;
                            setDraft({ type });
                            setNotice(undefined);
                            body.current?.scrollTo(0, 0);
                          }
                        : undefined
                    }
                  />
                  {active &&
                    type &&
                    menu.ai?.drafts.includes(type) &&
                    !canStart(menu, card.query.topic) && (
                      <p>{t("ai.ineligible")}</p>
                    )}
                </>
              ) : (
                <div className="space-y-4">
                  <div className="w-fit rounded-2xl bg-brand-50 p-4 dark:bg-gray-800">
                    {!hint && (
                      <h2 className="mb-2 text-lg font-bold">{t("ready")}</h2>
                    )}
                    <p className="leading-relaxed">
                      {hint
                        ? t(
                            active && hint.hint === "unsupported"
                              ? "hint.blocked"
                              : "hint." + hint.hint,
                          )
                        : t(active ? "ai.intro" : "intro")}
                    </p>
                    {assisted && (
                      <p className="mt-2 text-xs">{t("ai.assisted")}</p>
                    )}
                  </div>
                  {hint?.hint === "period" &&
                  menu.topics.includes("history") ? (
                    <div className="flex flex-wrap gap-2">
                      {([1, 7, 30] as const).map((days) => (
                        <button
                          key={days}
                          className={outline}
                          onClick={() => load({ topic: "history", days })}
                        >
                          {t(days === 1 ? "day" : "days", { n: days })}
                        </button>
                      ))}
                    </div>
                  ) : hint?.hint === "window" &&
                    menu.topics.includes("care") ? (
                    <div className="flex flex-wrap gap-2">
                      {(["today", "upcoming"] as const).map((window) => (
                        <button
                          key={window}
                          className={outline}
                          onClick={() =>
                            dispatch({
                              query: { topic: "care", window },
                              draft: hint.draft,
                            })
                          }
                        >
                          {t(window)}
                        </button>
                      ))}
                    </div>
                  ) : (
                    chips(options.slice(0, hint?.choices ? undefined : 3))
                  )}
                </div>
              ))}
          </div>
          {!explain && !composing && (
            <form
              className="border-t border-gray-100 p-3 pb-[max(12px,env(safe-area-inset-bottom))] dark:border-gray-700"
              onSubmit={(e) => {
                e.preventDefault();
                submit();
              }}
            >
              <div className="flex items-center gap-2">
                <textarea
                  rows={1}
                  aria-label={t("ask")}
                  placeholder={placeholder}
                  value={input}
                  onChange={(e) => setInput(e.target.value)}
                  onKeyDown={(e) => {
                    if (
                      e.key === "Enter" &&
                      !e.shiftKey &&
                      !e.nativeEvent.isComposing
                    ) {
                      e.preventDefault();
                      void submit();
                    }
                  }}
                  maxLength={active ? 400 : 160}
                  autoComplete="off"
                  className="max-h-28 min-h-12 min-w-0 flex-1 resize-none rounded-xl border border-gray-300 bg-transparent px-3 py-2.5 text-base focus:border-kps-primary dark:border-gray-600"
                />
                <button
                  className={primary + " size-12"}
                  type="submit"
                  aria-label={t("send")}
                  disabled={!input.trim() || busy || !menu}
                >
                  <ArrowRightIcon className="size-5 fill-current" />
                </button>
              </div>
              <p className="mt-2 text-center text-[11px] text-gray-500 dark:text-gray-400">
                {active && menu?.ai && (
                  <span className="block font-semibold">
                    {t(menu.ai.remaining ? "ai.limits" : "ai.quota", {
                      n: menu.ai.remaining,
                      drafts: menu.ai.drafts.length
                        ? Math.min(menu.ai.draftsRemaining, menu.ai.remaining)
                        : 0,
                    })}
                  </span>
                )}
                {t("privacy")}
              </p>
            </form>
          )}
        </section>
        {expanded && wide && (
          <aside
            inert={composing || explain || thinking}
            className={
              container +
              " hidden overflow-y-auto p-5 min-[1200px]:block " +
              height
            }
          >
            {card && menu?.result?.rows?.length ? (
              <AssistantCard {...card} ask={load} side />
            ) : (
              <>
                <h2 className="mb-4 text-xl font-bold">{t("suggested")}</h2>
                {menu && chips(menu.topics)}
              </>
            )}
          </aside>
        )}
      </div>
    </div>
  );
}
