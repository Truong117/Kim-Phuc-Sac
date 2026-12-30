import { apiRequest, AuthServiceError } from "@/services/apiClient";
import { readAuthEndpoint, type AuthStartup } from "@/services/authStartup";
import type { AuthUser, LoginCredentials } from "@/types/auth";

export { AuthServiceError } from "@/services/apiClient";

let currentUserRequest: Promise<AuthUser | null> | null = null;

export const getCsrfCookie = async (startup?: AuthStartup) => {
  await readAuthEndpoint<void>("/sanctum/csrf-cookie", startup);
};

export const login = async (
  credentials: LoginCredentials,
  startup?: AuthStartup,
) => {
  await getCsrfCookie(startup);
  startup?.signal.throwIfAborted();

  return apiRequest<AuthUser>("/api/auth/login", {
    method: "POST",
    body: JSON.stringify(credentials),
    signal: startup?.signal,
  });
};

async function readSession(startup?: AuthStartup) {
  try {
    return await readAuthEndpoint<AuthUser>("/api/auth/me", startup);
  } catch (error) {
    if (
      error instanceof AuthServiceError &&
      [401, 419].includes(error.status)
    ) {
      return null;
    }
    throw error;
  }
}

export const getCurrentUser = (startup?: AuthStartup) => {
  // The startup signal belongs to its screen, not to shared session refreshes.
  if (startup) return readSession(startup);
  if (!currentUserRequest) {
    currentUserRequest = readSession().finally(() => {
      currentUserRequest = null;
    });
  }

  return currentUserRequest;
};

export const logout = async () => {
  await apiRequest<void>("/api/auth/logout", { method: "POST" });
};
