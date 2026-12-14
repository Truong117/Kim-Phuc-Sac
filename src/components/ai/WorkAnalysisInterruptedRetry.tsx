import { useEffect, useId, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import { Modal } from "@/components/ui/modal";
import { useModal } from "@/hooks/useModal";
import { ApiServiceError } from "@/services/apiClient";
import { retryInterruptedWorkAnalysis } from "@/services/workReportAnalysisService";
import type { WorkReportAnalysis } from "@/types/workReportAnalysis";

export default function WorkAnalysisInterruptedRetry({
  run,
  onRecovered,
}: {
  run: WorkReportAnalysis;
  onRecovered: () => void;
}) {
  const { t } = useTranslation("common", {
    keyPrefix: "workReportAnalysis.interruptedRetry",
  });
  const { isOpen, openModal, closeModal } = useModal();
  const heading = useId();
  const [selection, setSelection] = useState<{
    id: number;
    name: string;
    key: string;
  }>();
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string>();
  const request = useRef<AbortController | null>(null);
  useEffect(() => () => request.current?.abort(), []);

  const submit = async () => {
    if (!selection || !accepted || request.current) return;
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    setError(undefined);
    try {
      await retryInterruptedWorkAnalysis(
        run.id,
        selection.id,
        selection.key,
        controller.signal,
      );
      if (controller.signal.aborted) return;
      closeModal();
      onRecovered();
    } catch (err) {
      if (controller.signal.aborted) return;
      setError(
        err instanceof ApiServiceError && err.status > 0
          ? Object.values(err.validationErrors ?? {})
              .flat()
              .join(" ") || t("error")
          : t("networkError"),
      );
    } finally {
      if (!controller.signal.aborted) setBusy(false);
      if (request.current === controller) request.current = null;
    }
  };

  return (
    <>
      {Boolean(run.interrupted_units?.length) && (
        <div className="flex flex-wrap gap-2">
          {run.interrupted_units?.map((unit) => {
            const name =
              run.employees.find(
                (person) => person.employee_id === unit.employee_id,
              )?.name ?? String(unit.employee_id);
            return (
              <Button
                key={unit.id}
                variant="outline"
                size="sm"
                onClick={() => {
                  setSelection((previous) =>
                    previous?.id === unit.id
                      ? previous
                      : { id: unit.id, name, key: crypto.randomUUID() },
                  );
                  setAccepted(false);
                  setError(undefined);
                  openModal();
                }}
              >
                {t("button", { name })}
              </Button>
            );
          })}
        </div>
      )}
      <Modal
        isOpen={isOpen}
        onClose={() => {
          if (!busy) closeModal();
        }}
        ariaLabelledBy={heading}
        className="m-4 max-w-xl p-6"
      >
        <h2
          id={heading}
          className="text-lg font-semibold text-gray-900 dark:text-white"
        >
          {t("title", { name: selection?.name })}
        </h2>
        <p className="mt-4 text-sm leading-6 text-gray-700 dark:text-gray-300">
          {t("description")}
        </p>
        <p className="mt-3 text-sm leading-6 text-warning-700 dark:text-warning-300">
          {t("cost")}
        </p>
        <label className="mt-4 flex items-start gap-3 text-sm text-gray-800 dark:text-gray-200">
          <input
            type="checkbox"
            checked={accepted}
            disabled={busy}
            onChange={(event) => setAccepted(event.target.checked)}
            className="mt-1 accent-kps-primary"
          />
          {t("acknowledge")}
        </label>
        {error && (
          <p
            role="alert"
            className="mt-3 text-sm text-error-600 dark:text-error-400"
          >
            {error}
          </p>
        )}
        <div className="mt-6 flex flex-wrap justify-end gap-3">
          <Button variant="outline" disabled={busy} onClick={closeModal}>
            {t("cancel")}
          </Button>
          <Button disabled={busy || !accepted} onClick={() => void submit()}>
            {t(busy ? "working" : "confirm")}
          </Button>
        </div>
      </Modal>
    </>
  );
}
