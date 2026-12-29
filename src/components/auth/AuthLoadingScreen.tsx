import BrandMark from "@/components/common/BrandMark";
import Button from "@/components/ui/button/Button";
import { useAuth } from "@/hooks/useAuth";
import { useTranslation } from "react-i18next";

export default function AuthLoadingScreen() {
  const { t } = useTranslation();
  const { sessionStatus, retrySession } = useAuth();

  return (
    <div className="flex min-h-screen items-center justify-center bg-gray-50 px-4 dark:bg-gray-950">
      <div className="flex max-w-sm flex-col items-center gap-5 text-center">
        <BrandMark />
        {sessionStatus === "unavailable" ? (
          <>
            <p
              role="alert"
              className="text-theme-sm text-gray-700 dark:text-gray-300"
            >
              {t("auth.unavailable")}
            </p>
            <Button
              type="button"
              onClick={retrySession}
              className="!bg-kps-primary"
            >
              {t("auth.retry")}
            </Button>
          </>
        ) : (
          <>
            <span
              className="size-8 animate-spin rounded-full border-4 border-gray-200 border-t-kps-primary motion-reduce:animate-none dark:border-gray-800 dark:border-t-kps-primary"
              aria-hidden="true"
            />
            <p
              role="status"
              className="text-theme-sm text-gray-600 dark:text-gray-300"
            >
              {sessionStatus === "waking"
                ? t("auth.waking")
                : t("auth.initializing")}
            </p>
          </>
        )}
      </div>
    </div>
  );
}
