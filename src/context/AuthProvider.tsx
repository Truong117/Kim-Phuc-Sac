import { AuthContext, type AuthContextValue } from "@/context/AuthContext";
import { subscribeToSessionExpiration } from "@/services/apiClient";
import { AuthServiceError } from "@/services/authService";
import * as authService from "@/services/authService";
import type { AuthUser, LoginCredentials } from "@/types/auth";
import {
  endChristmasSession,
  startChristmasSession,
} from "@/utils/christmasCampaign";
import { useCallback, useEffect, useMemo, useState } from "react";

export default function AuthProvider({ children }: React.PropsWithChildren) {
  const [currentUser, setCurrentUser] = useState<AuthUser | null>(null);
  const [isInitializing, setIsInitializing] = useState(true);

  useEffect(
    () => subscribeToSessionExpiration(() => setCurrentUser(null)),
    [],
  );

  useEffect(() => {
    let isActive = true;

    authService
      .getCurrentUser()
      .then((user) => {
        if (isActive) {
          setCurrentUser(user);
        }
      })
      .catch(() => {
        if (isActive) {
          setCurrentUser(null);
        }
      })
      .finally(() => {
        if (isActive) {
          setIsInitializing(false);
        }
      });

    return () => {
      isActive = false;
    };
  }, []);

  const login = useCallback(async (credentials: LoginCredentials) => {
    const user = await authService.login(credentials);
    startChristmasSession(user.id);
    setCurrentUser(user);
  }, []);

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
      if (currentUser) endChristmasSession(currentUser.id);
      setCurrentUser(null);
    } catch (error) {
      if (
        error instanceof AuthServiceError &&
        [401, 419].includes(error.status)
      ) {
        if (currentUser) endChristmasSession(currentUser.id);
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
      isInitializing,
      login,
      logout,
      refreshCurrentUser,
      updateCurrentUser,
    }),
    [
      currentUser,
      isInitializing,
      login,
      logout,
      refreshCurrentUser,
      updateCurrentUser,
    ],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
