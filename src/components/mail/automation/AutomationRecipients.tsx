import { useEffect, useId, useState } from "react";
import { useTranslation } from "react-i18next";
import { Modal } from "@/components/ui/modal";
import Button from "@/components/ui/button/Button";
import { getAutomationRecipients } from "@/services/reportAutomationService";
import { formatDateOnly } from "@/utils/dateOnly";
import { automationTime } from "@/utils/reportAutomation";
import type {
  AutomationCycle,
  AutomationRecipientsPage,
} from "@/types/reportAutomation";
import AutomationStatus, { AutomationReason } from "./AutomationStatus";
import AutomationPagination from "./AutomationPagination";

export default function AutomationRecipients({
  cycle,
  onClose,
}: {
  cycle: AutomationCycle;
  onClose: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "reportAutomation" });
  const heading = useId();
  const [request, setRequest] = useState<{
    audience: "company" | "personal";
    page: number;
    version: number;
  }>({ audience: "company", page: 1, version: 0 });
  const [result, setResult] = useState<{
    request: typeof request;
    data: AutomationRecipientsPage | null;
  } | null>(null);
  useEffect(() => {
    const controller = new AbortController();
    getAutomationRecipients(
      cycle.id,
      request.audience,
      request.page,
      controller.signal,
    )
      .then(({ data }) => {
        if (!controller.signal.aborted) setResult({ request, data });
      })
      .catch(() => {
        if (!controller.signal.aborted) setResult({ request, data: null });
      });
    return () => controller.abort();
  }, [cycle.id, request]);
  const current = result?.request === request ? result : null;
  const data = current?.data;
  return (
    <Modal
      isOpen
      onClose={onClose}
      aboveNavigation
      ariaLabelledBy={heading}
      className="max-h-[90dvh] max-w-3xl overflow-y-auto p-4 sm:p-6"
    >
      <div className="space-y-4 kps-ai-theme">
        <h3
          id={heading}
          className="pe-10 text-lg font-semibold text-gray-900 dark:text-white"
        >
          {t("recipientsTitle")}
        </h3>
        <p className="text-sm text-gray-600 dark:text-gray-300">
          {t(`kinds.${cycle.kind}`)} · {formatDateOnly(cycle.start_date)} –{" "}
          {formatDateOnly(cycle.end_date)} · #{cycle.id}
        </p>
        <div
          role="group"
          aria-label={t("audience")}
          className="flex flex-wrap items-center gap-2"
        >
          {(
            [
              "company",
              ...(cycle.personal ? (["personal"] as const) : []),
            ] as const
          ).map((audience) => (
            <button
              type="button"
              key={audience}
              aria-pressed={request.audience === audience}
              onClick={() => {
                if (request.audience !== audience)
                  setRequest({ audience, page: 1, version: 0 });
              }}
              className={`min-h-11 rounded-lg px-3 py-2 text-sm font-medium ${request.audience === audience ? "bg-kps-primary text-white dark:bg-kps-primary" : "bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200"}`}
            >
              {t(audience === "company" ? "companyMail" : "personalMail")}
            </button>
          ))}
          <Button
            type="button"
            variant="outline"
            onClick={() =>
              setRequest({ ...request, version: request.version + 1 })
            }
          >
            {t("reloadRecipients")}
          </Button>
        </div>
        <p className="text-xs leading-6 text-gray-500 dark:text-gray-400">
          {t("recipientsHint")}
        </p>
        {current === null ? (
          <p role="status" className="text-sm text-gray-600 dark:text-gray-300">
            {t("loading")}
          </p>
        ) : !data ? (
          <p
            role="alert"
            className="text-sm text-error-600 dark:text-error-400"
          >
            {t("loadError")}
          </p>
        ) : !data.schema_ready ? (
          <p className="text-sm text-warning-700 dark:text-warning-400">
            {t("setupRequired")}
          </p>
        ) : data.recipients.length === 0 ? (
          <p className="text-sm text-gray-600 dark:text-gray-300">
            {t("noRecipientsRecorded")}
          </p>
        ) : (
          <>
            <div
              role="region"
              tabIndex={0}
              aria-label={t("recipientList")}
              className="custom-scrollbar max-h-96 overflow-y-auto rounded-lg pe-2 focus-visible:outline-2 focus-visible:outline-kps-primary"
            >
              <ul className="divide-y divide-gray-200 dark:divide-gray-800">
                {data.recipients.map((row) => (
                  <li
                    key={row.id}
                    className="space-y-2 py-3 text-sm text-gray-700 dark:text-gray-300"
                  >
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <p className="font-semibold break-words text-gray-900 dark:text-white">
                        {row.name || t("accountId", { id: row.user_id })}
                      </p>
                      <AutomationStatus
                        category="recipient"
                        status={row.status}
                      />
                    </div>
                    <p className="break-all">{row.email || t("noEmail")}</p>
                    {row.email ? (
                      <p className="text-xs text-gray-500 dark:text-gray-400">
                        {t(
                          row.email_source === "snapshot"
                            ? "snapshotEmail"
                            : "currentEmail",
                        )}
                      </p>
                    ) : null}
                    <AutomationReason code={row.error_code} />
                    {row.accepted_at ? (
                      <p className="text-xs">
                        {t("acceptedAt")}: {automationTime(row.accepted_at)}
                      </p>
                    ) : null}
                    {row.message_id ? (
                      <p className="text-xs break-all text-gray-500 dark:text-gray-400">
                        {t("messageId")}: {row.message_id}
                      </p>
                    ) : (
                      <p className="text-xs text-gray-500 dark:text-gray-400">
                        {t("noMessageCreated")}
                      </p>
                    )}
                  </li>
                ))}
              </ul>
            </div>
            <AutomationPagination
              meta={data.meta}
              label={t("recipientPagination")}
              onPage={(page) => setRequest({ ...request, page })}
            />
          </>
        )}
        <Button type="button" variant="outline" onClick={onClose}>
          {t("close")}
        </Button>
      </div>
    </Modal>
  );
}
