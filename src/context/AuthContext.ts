import type { AuthStartup } from "@/services/authStartup";
import type { AuthUser, LoginCredentials } from "@/types/auth";
import { createContext } from "react";

export type AuthContextValue = {
  currentUser: AuthUser | null;
  isAuthenticated: boolean;
  sessionStatus: "checking" | "waking" | "unavailable" | "ready";
  retrySession: () => void;
  login: (credentials: LoginCredentials, startup: AuthStartup) => Promise<void>;
  logout: () => Promise<void>;
  refreshCurrentUser: () => Promise<void>;
  updateCurrentUser: (user: AuthUser) => void;
};

export const AuthContext = createContext<AuthContextValue | undefined>(
  undefined,
);
