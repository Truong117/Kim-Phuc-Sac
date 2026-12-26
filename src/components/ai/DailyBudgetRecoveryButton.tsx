import { useId } from "react";
import { useTranslation } from "react-i18next";
import Button from "@/components/ui/button/Button";
import { Modal } from "@/components/ui/modal";
import { useModal } from "@/hooks/useModal";
import { formatDateOnly } from "@/utils/dateOnly";

interface DailyBudgetRecoveryButtonProps {
  date: string;
  count: number;
  busy: boolean;
  onConfirm: () => void;
}

export default function DailyBudgetRecoveryButton({
  date,
  count,
  busy,
  onConfirm,
}: DailyBudgetRecoveryButtonProps) {
  const { t } = useTranslation("common", { keyPrefix: "dailyDocuments" });
  const { isOpen, openModal, closeModal } = useModal();
  const titleId = useId();

  return (
    <>
      <Button variant="outline" onClick={openModal} disabled={busy}>
        {t("recoverBudget", { count })}
      </Button>
      <Modal
        isOpen={isOpen}
        onClose={closeModal}
        className="max-w-lg p-6"
        ariaLabelledBy={titleId}
        showCloseButton={false}
      >
        <h3
          id={titleId}
          className="font-semibold text-gray-900 dark:text-white"
        >
          {t("recoverBudgetTitle", { date: formatDateOnly(date) })}
        </h3>
        <p className="mt-3 text-sm text-gray-700 dark:text-gray-300">
          {t("recoverBudgetScope", { count })}
        </p>
        <p className="mt-3 text-sm text-warning-700 dark:text-warning-400">
          {t("recoverBudgetCost")}
        </p>
        <div className="mt-5 flex flex-wrap justify-end gap-3">
          <Button variant="outline" onClick={closeModal}>
            {t("cancel")}
          </Button>
          <Button
            disabled={busy}
            onClick={() => {
              closeModal();
              onConfirm();
            }}
          >
            {t("recoverBudgetConfirm")}
          </Button>
        </div>
      </Modal>
    </>
  );
}
