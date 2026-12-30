import { useCallback, useLayoutEffect, useMemo, useSyncExternalStore } from "react";
import { useLocation } from "react-router";
import { useAuth } from "@/hooks/useAuth";
import { useAuthorization } from "@/hooks/useAuthorization";
import { useModal } from "@/hooks/useModal";
import {
  activeCampaign,
  greetingSession,
  nextBoundary,
} from "@/utils/greetingCampaign";

function watchDates(notify: () => void) {
  let timer: number;
  function schedule() {
    window.clearTimeout(timer);
    const now = Date.now();
    const boundary = nextBoundary(now);
    if (boundary != null && now < boundary) {
      timer = window.setTimeout(
        refresh,
        Math.min(boundary - now, 2_147_483_647),
      );
    }
  }
  function refresh() {
    schedule();
    notify();
  }
  schedule();
  document.addEventListener("visibilitychange", refresh);
  window.addEventListener("pageshow", refresh);
  return () => {
    window.clearTimeout(timer);
    document.removeEventListener("visibilitychange", refresh);
    window.removeEventListener("pageshow", refresh);
  };
}

const inactive = () => "expired";
const readEvent = "kps:greeting-read";

function watchSession(notify: () => void) {
  window.addEventListener("storage", notify);
  window.addEventListener(readEvent, notify);
  return () => {
    window.removeEventListener("storage", notify);
    window.removeEventListener(readEvent, notify);
  };
}

export function useGreetingCampaign() {
  const { currentUser } = useAuth();
  const { workspaces } = useAuthorization();
  const { pathname } = useLocation();
  const atHome = workspaces.some((workspace) => workspace.home === pathname);
  const { isOpen, openModal, closeModal } = useModal();
  const campaign = useSyncExternalStore(watchDates, activeCampaign);
  const userId = currentUser?.id;
  const session = useMemo(
    () => (campaign && userId != null ? greetingSession(userId, campaign) : null),
    [campaign, userId],
  );
  const status = useSyncExternalStore(
    watchSession,
    session?.status ?? inactive,
  );
  const active = !!session && status !== "expired";

  // Subscribe before the first visible frame so an early keypress isn't lost.
  useLayoutEffect(() => {
    // Deep links to a report, the mail editor, etc. must stay interactive.
    if (!atHome || !session || session.status() !== "new") return;
    let cancelled = false;
    let timer: number;
    const ready = () => !cancelled && !document.hidden &&
      window.location.pathname === pathname;
    const busy = () =>
      document.activeElement?.matches("input, textarea, select, [contenteditable=true]") ||
      !!document.querySelector('dialog[open], [role="dialog"][aria-modal="true"]');
    // If work has already begun, leave the gift in the header for this login.
    const interacted = () => {
      if (!ready()) return;
      cancelled = true;
      window.clearTimeout(timer);
      if (session.status() === "new") session.open();
    };
    const schedule = () => {
      window.clearTimeout(timer);
      if (!ready() || session.status() !== "new") return;
      timer = window.setTimeout(() => {
        if (busy()) return interacted();
        void session.claim(ready).then((show) => {
          if (show && ready() && !busy() && session.status() === "shown") openModal();
        });
      }, 900);
    };
    schedule();
    document.addEventListener("pointerdown", interacted, true);
    document.addEventListener("keydown", interacted, true);
    document.addEventListener("beforeinput", interacted, true);
    document.addEventListener("visibilitychange", schedule);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
      document.removeEventListener("pointerdown", interacted, true);
      document.removeEventListener("keydown", interacted, true);
      document.removeEventListener("beforeinput", interacted, true);
      document.removeEventListener("visibilitychange", schedule);
    };
  }, [session, openModal, atHome, pathname]);

  const open = useCallback(() => {
    if (session?.open()) openModal();
  }, [session, openModal]);
  const markRead = useCallback(() => {
    session?.markRead();
    window.dispatchEvent(new Event(readEvent));
  }, [session]);

  return {
    active,
    name: campaign?.name,
    index: active ? session.index() : 0,
    visible: active && isOpen,
    read: active && status === "read",
    open,
    close: closeModal,
    markRead,
  };
}
