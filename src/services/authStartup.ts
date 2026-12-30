import { apiRequest, AuthServiceError } from "@/services/apiClient";

export type AuthStartup = {
  signal: AbortSignal;
  onWaiting: (waiting: boolean) => void;
};

const retryDelays = [5_000, 10_000, 15_000, 25_000, 30_000];
const transientStatuses = [0, 408, 502, 503, 504, 520, 521, 522, 523, 524];

function pause(ms: number, signal: AbortSignal) {
  return new Promise<void>((resolve, reject) => {
    const timer = setTimeout(() => {
      signal.removeEventListener("abort", cancel);
      resolve();
    }, ms);
    function cancel() {
      clearTimeout(timer);
      reject(signal.reason);
    }
    signal.addEventListener("abort", cancel, { once: true });
  });
}

// Only bootstrap reads can be replayed. Never wrap login or other writes here.
export async function readAuthEndpoint<T>(
  path: "/api/auth/me" | "/sanctum/csrf-cookie",
  startup?: AuthStartup,
): Promise<T> {
  if (!startup) return apiRequest<T>(path);

  const { signal, onWaiting } = startup;
  const deadline = Date.now() + 105_000;
  const notice = setTimeout(() => onWaiting(true), 3_000);
  try {
    for (let attempt = 0; ; attempt++) {
      signal.throwIfAborted();
      const remaining = deadline - Date.now();
      if (remaining <= 0) throw new AuthServiceError(0);
      const controller = new AbortController();
      const timeout = setTimeout(
        () => controller.abort(),
        Math.min(20_000, remaining),
      );
      try {
        return await apiRequest<T>(path, {
          signal: AbortSignal.any([signal, controller.signal]),
          cache: "no-store",
        });
      } catch (error) {
        signal.throwIfAborted();
        // A waking proxy can also return a 200 HTML page instead of API JSON.
        const transient =
          controller.signal.aborted ||
          error instanceof SyntaxError ||
          (error instanceof AuthServiceError &&
            transientStatuses.includes(error.status));
        if (!transient) throw error;
        const delay = retryDelays[attempt];
        if (!delay || Date.now() + delay >= deadline) {
          throw new AuthServiceError(0);
        }
      } finally {
        clearTimeout(timeout);
      }
      onWaiting(true);
      await pause(retryDelays[attempt], signal);
    }
  } finally {
    clearTimeout(notice);
    if (!signal.aborted) onWaiting(false);
  }
}
