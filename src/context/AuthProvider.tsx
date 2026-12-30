import { AuthContext, type AuthContextValue } from "@/context/AuthContext";
import { subscribeToSessionExpiration } from "@/services/apiClient";
import { AuthServiceError } from "@/services/authService";
import * as authService from "@/services/authService";
import type { AuthUser } from "@/types/auth";
import {
  endGreetingSession,
  startGreetingSession,
} from "@/utils/greetingCampaign";
import { useCallback, useEffect, useMemo, useState } from "react";

export default function AuthProvider({ children }: React.PropsWithChildren) {
  const [currentUser, setCurrentUser] = useState<AuthUser | null>(null);
  const [sessionStatus, setSessionStatus] =
    useState<AuthContextValue["sessionStatus"]>("checking");
  const checking = sessionStatus === "checking" || sessionStatus === "waking";

  useEffect(() => subscribeToSessionExpiration(() => setCurrentUser(null)), []);

  useEffect(() => {
    if (!checking) return;
    const controller = new AbortController();
    const { signal } = controller;
    // StrictMode can tear down the first effect before the request starts.
    queueMicrotask(async () => {
      if (signal.aborted) return;
      try {
        const user = await authService.getCurrentUser({
          signal,
          onWaiting: (waiting) => {
            if (waiting) setSessionStatus("waking");
          },
        });
        if (!signal.aborted) {
          setCurrentUser(user);
          setSessionStatus("ready");
        }
      } catch {
        if (!signal.aborted) setSessionStatus("unavailable");
      }
    });
    return () => controller.abort();
  }, [checking]);

  const login = useCallback<AuthContextValue["login"]>(
    async (credentials, startup) => {
      const user = await authService.login(credentials, startup);
      startGreetingSession(user.id);
      setCurrentUser(user);
    },
    [],
  );

  const refreshCurrentUser = useCallback(async () => {
    const user = await authService.getCurrentUser();
    setCurrentUser(user);
  }, []);

  const updateCurrentUser = useCallback((user: AuthUser) => {
    setCurrentUser(user);
  }, []);

  const logout = useCallback(async () => {
    try {
      await authService.logout();
      if (currentUser) endGreetingSession(currentUser.id);
      setCurrentUser(null);
    } catch (error) {
      if (
        error instanceof AuthServiceError &&
        [401, 419].includes(error.status)
      ) {
        if (currentUser) endGreetingSession(currentUser.id);
        setCurrentUser(null);
        return;
      }

      throw error;
    }
  }, [currentUser]);

  const value = useMemo<AuthContextValue>(
    () => ({
      currentUser,
      isAuthenticated: currentUser !== null,
      sessionStatus,
      retrySession: () => setSessionStatus("checking"),
      login,
      logout,
      refreshCurrentUser,
      updateCurrentUser,
    }),
    [
      currentUser,
      sessionStatus,
      login,
      logout,
      refreshCurrentUser,
      updateCurrentUser,
    ],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
