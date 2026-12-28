import { useCallback, useEffect, useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router";
import { useTranslation } from "react-i18next";
import {
  ArrowRightIcon,
  ChatIcon,
  CloseIcon,
  PlusIcon,
  GridIcon,
} from "@/icons";
import { useSidebar } from "@/context/SidebarContext";
import { useAuth } from "@/hooks/useAuth";
import { websiteLeadsEnabled } from "@/services/websiteLeadService";
import { useAuthorization } from "@/hooks/useAuthorization";
import { apiRequest, ApiServiceError } from "@/services/apiClient";
import {
  matchQuestion,
  sourceScope,
  suggestions,
  type Menu,
  type Topic,
  type Query,
  type Hint,
} from "./assistant";
import AssistantCard, { outline, primary } from "./AssistantCard";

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
  const expanded = pathname.replace(/\/$/, "") === "/ai/assistant";
  const { isMobileOpen } = useSidebar();
  const [floating, setFloating] = useState<string>();
  const visible = expanded || floating === key;
  const [menu, setMenu] = useState<Menu>();
  const [full, setFull] = useState(false);
  const [all, setAll] = useState(false);
  const [hint, setHint] = useState<{ hint: Hint; choices?: Topic[] }>();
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
    async (next?: Query, showList = false, to?: string) => {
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
        setMenu(data);
        if (to) {
          if (
            data.result?.to !== to &&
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
    const refresh = () => void load(last.current);
    refresh();
    function focusBack() {
      if (!document.hidden) refresh();
    }
    document.addEventListener("visibilitychange", focusBack);
    return () => {
      request.current?.abort();
      document.removeEventListener("visibilitychange", focusBack);
    };
  }, [visible, load, key]);
  const close = useCallback(() => {
    if (expanded) {
      if (previous.current) {
        previous.current = undefined;
        navigate(-1);
      } else navigate("/");
    } else {
      setFloating(undefined);
      requestAnimationFrame(() => launcher.current?.focus());
    }
  }, [expanded, navigate]);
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
          "button:enabled,input:enabled,summary",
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
    setInput("");
    void load();
  };
  function submit() {
    if (!input.trim() || !menu || busy) return;
    const match = matchQuestion(input, menu, query);
    setInput("");
    if ("topic" in match) void load(match);
    else {
      setHint(match);
      setError(undefined);
      setQuery(undefined);
      last.current = undefined;
      setAll(false);
      body.current?.scrollTo(0, 0);
    }
  }
  function select(topic: Topic) {
    setInput("");
    void load({ topic });
  }
  const options = menu ? suggestions(pathname, menu, hint?.choices) : [];
  const chips = (items: Topic[]) => (
    <div className="flex flex-wrap gap-2">
      {items.map((topic) => (
        <button
          key={topic}
          className={outline + " text-start"}
          onClick={() => select(topic)}
        >
          {t("topic." + topic)}
        </button>
      ))}
    </div>
  );
  const card =
    menu?.result && query
      ? { menu, query, full, setFull, expanded }
      : undefined;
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
            {t("readOnly")}
          </span>
          <button className={outline + " ms-auto"} onClick={reset}>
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
            <p className="text-xs">{t("readOnly")}</p>
          </div>
          <button
            className="p-3"
            aria-label={t("new")}
            title={t("new")}
            onClick={reset}
          >
            <PlusIcon className="size-5" />
          </button>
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
            {menu && (
              <button
                className="shrink-0 py-2 font-semibold text-brand-700 dark:text-brand-200"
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
            {busy && <p role="status">{t("loading")}</p>}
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
              (all ? (
                chips(menu.topics)
              ) : card ? (
                <AssistantCard {...card} ask={load} />
              ) : (
                <div className="space-y-4">
                  <div className="w-fit rounded-2xl bg-brand-50 p-4 dark:bg-gray-800">
                    {!hint && (
                      <h2 className="mb-2 text-lg font-bold">{t("ready")}</h2>
                    )}
                    <p className="leading-relaxed">
                      {hint ? t("hint." + hint.hint) : t("intro")}
                    </p>
                  </div>
                  {chips(options.slice(0, 3))}
                </div>
              ))}
          </div>
          <form
            className="border-t border-gray-100 p-3 pb-[max(12px,env(safe-area-inset-bottom))] dark:border-gray-700"
            onSubmit={(e) => {
              e.preventDefault();
              submit();
            }}
          >
            <div className="flex items-center gap-2">
              <input
                aria-label={t("ask")}
                placeholder={t("ready")}
                value={input}
                onChange={(e) => setInput(e.target.value)}
                maxLength={160}
                autoComplete="off"
                className="h-12 min-w-0 flex-1 rounded-xl border border-gray-300 bg-transparent px-3 text-base focus:border-kps-primary dark:border-gray-600"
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
              {t("privacy")}
            </p>
          </form>
        </section>
        {expanded && (
          <aside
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
