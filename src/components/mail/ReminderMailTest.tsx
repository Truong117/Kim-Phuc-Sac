import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import { Modal } from "@/components/ui/modal";
import Label from "@/components/form/Label";
import Select from "@/components/form/Select";
import { useModal } from "@/hooks/useModal";
import { useReminderMailTest } from "@/hooks/useReminderMailTest";
import type { MailRecipient } from "@/services/mailService";
import MailMessageStatus from "./MailMessageStatus";

export default function ReminderMailTest({
  recipients,
  disabled,
  storageKey,
  onBusyChange,
  onComplete,
}: {
  recipients: MailRecipient[];
  disabled: boolean;
  storageKey: string;
  onBusyChange: (busy: boolean) => void;
  onComplete: () => Promise<void>;
}) {
  const { t } = useTranslation();
  const modal = useModal();
  const test = useReminderMailTest(storageKey, onBusyChange, onComplete);
  const eligible = recipients.filter(
    (person) => person.reminder_test_allowed ?? person.send_allowed,
  );
  const selected = eligible.find((person) => person.id === test.recipientId);
  const canSend =
    !disabled &&
    !test.busy &&
    !!test.preview &&
    test.statusKnown &&
    !!selected &&
    (!test.result || test.result.status === "queued");
  return (
    <>
      <Button
        variant="outline"
        disabled={disabled || test.busy}
        className="max-w-full whitespace-normal"
        onClick={() => {
          modal.openModal();
          void test.load();
        }}
      >
        {t("reminderTest.open")}
      </Button>
      <Modal
        isOpen={modal.isOpen}
        onClose={() => {
          if (!test.busy) modal.closeModal();
        }}
        ariaLabelledBy="reminder-test-title"
        className="max-w-2xl p-5 sm:p-6"
      >
        <div className="max-h-[80vh] min-w-0 space-y-4 overflow-y-auto overscroll-contain pe-1">
          <h2
            id="reminder-test-title"
            className="text-lg font-semibold text-gray-900 dark:text-white"
          >
            {t("reminderTest.open")}
          </h2>
          <p className="text-sm text-gray-600 dark:text-gray-300">
            {t("reminderTest.description")}
          </p>
          <div>
            <Label htmlFor="reminder-test-recipient">
              {t("reminderTest.recipient")}
            </Label>
            <Select
              id="reminder-test-recipient"
              value={test.recipientId}
              onChange={test.select}
              disabled={test.busy || !!test.pending}
              placeholder={t("reminderTest.choose")}
              options={eligible.map((person) => ({
                value: person.id,
                label: `${person.name} — ${person.email}`,
              }))}
            />
            {selected && (
              <p className="mt-2 text-sm break-all text-gray-600 dark:text-gray-300">
                {selected.email}
              </p>
            )}
            {!eligible.length && (
              <p className="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {t("reminderTest.noRecipients")}
              </p>
            )}
          </div>
          {test.preview && (
            <div className="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
              <p className="font-semibold break-words text-gray-900 dark:text-white">
                {test.preview.subject}
              </p>
              <p className="mt-3 text-sm break-words whitespace-pre-wrap text-gray-700 dark:text-gray-200">
                {test.preview.body}
              </p>
            </div>
          )}
          {test.error && (
            <p
              role="alert"
              className="text-sm text-error-600 dark:text-error-400"
            >
              {t(test.error)}
            </p>
          )}
          {test.result && (
            <div
              role="status"
              className="space-y-2 text-sm text-gray-700 dark:text-gray-200"
            >
              <MailMessageStatus status={test.result.status} />
              <p className="break-all">{test.result.recipient_email}</p>
              {test.result.status === "accepted" && (
                <p>{t("reminderTest.accepted")}</p>
              )}
              {test.result.error_code && (
                <p>
                  {t(`mailUi.errors.${test.result.error_code}`, {
                    defaultValue: t("mailUi.deliveryError"),
                  })}
                </p>
              )}
            </div>
          )}
          {test.pending && (
            <p className="text-xs text-gray-500 dark:text-gray-400">
              {t("reminderTest.savedRequest")}
            </p>
          )}
          <div className="flex flex-wrap gap-3">
            {(!test.result || test.result.status === "queued") && (
              <Button
                disabled={!canSend}
                onClick={() => void test.send()}
                className="max-w-full !bg-kps-primary whitespace-normal !text-white hover:!bg-kps-primary-hover"
              >
                {t(
                  test.busy
                    ? "mailUi.sending"
                    : test.result
                      ? "reminderTest.retryQueued"
                      : "reminderTest.send",
                )}
              </Button>
            )}
            <Button
              variant="outline"
              disabled={test.busy}
              onClick={() => void test.load()}
            >
              {t("reminderTest.refresh")}
            </Button>
            {test.result &&
              ["accepted", "failed", "cancelled"].includes(
                test.result.status,
              ) && (
                <Button
                  variant="outline"
                  disabled={test.busy}
                  onClick={() => void test.newTest()}
                >
                  {t("reminderTest.newTest")}
                </Button>
              )}
            <Button
              variant="outline"
              disabled={test.busy}
              onClick={modal.closeModal}
            >
              {t("reminderTest.close")}
            </Button>
          </div>
        </div>
      </Modal>
    </>
  );
}
