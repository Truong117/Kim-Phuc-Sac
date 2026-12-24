import { useCallback, useEffect, useMemo, useSyncExternalStore } from "react";
import { useAuth } from "@/hooks/useAuth";
import { useModal } from "@/hooks/useModal";
import {
  christmasEnd,
  christmasSession,
  christmasStart,
  isChristmasActive,
} from "@/utils/christmasCampaign";

function watchDates(notify: () => void) {
  let timer: number;
  function schedule() {
    window.clearTimeout(timer);
    const now = Date.now();
    const boundary = now < christmasStart ? christmasStart : christmasEnd;
    if (now < boundary) {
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
const readEvent = "kps:christmas-read";

function watchSession(notify: () => void) {
  window.addEventListener("storage", notify);
  window.addEventListener(readEvent, notify);
  return () => {
    window.removeEventListener("storage", notify);
    window.removeEventListener(readEvent, notify);
  };
}

export function useChristmasCampaign() {
  const { currentUser } = useAuth();
  const { isOpen, openModal, closeModal } = useModal();
  const withinDates = useSyncExternalStore(watchDates, isChristmasActive);
  const userId = currentUser?.id;
  const session = useMemo(
    () => (withinDates && userId != null ? christmasSession(userId) : null),
    [withinDates, userId],
  );
  const status = useSyncExternalStore(
    watchSession,
    session?.status ?? inactive,
  );
  const active = !!session && status !== "expired";

  useEffect(() => {
    if (!session || session.status() !== "new") return;
    let cancelled = false;
    let timer: number;
    const ready = () => !cancelled && !document.hidden;
    const schedule = () => {
      window.clearTimeout(timer);
      if (!ready() || session.status() !== "new") return;
      timer = window.setTimeout(() => {
        void session.claim(ready).then((show) => {
          if (show && !cancelled && session.status() === "shown") openModal();
        });
      }, 900);
    };
    schedule();
    document.addEventListener("visibilitychange", schedule);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
      document.removeEventListener("visibilitychange", schedule);
    };
  }, [session, openModal]);

  const open = useCallback(() => {
    if (session?.open()) openModal();
  }, [session, openModal]);
  const markRead = useCallback(() => {
    session?.markRead();
    window.dispatchEvent(new Event(readEvent));
  }, [session]);

  return {
    active,
    visible: active && isOpen,
    read: active && status === "read",
    open,
    close: closeModal,
    markRead,
  };
}
