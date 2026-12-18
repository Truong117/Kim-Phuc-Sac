import Label from "@/components/form/Label";
import TextArea from "@/components/form/input/TextArea";
import Button from "@/components/ui/button/Button";
import { UserCircleIcon } from "@/icons";
import { ApiServiceError } from "@/services/apiClient";
import { updateWebsiteLead } from "@/services/websiteLeadService";
import type { WebsiteLead, WebsiteLeadStatus } from "@/types/websiteLeads";
import { useState } from "react";
import { useTranslation } from "react-i18next";

interface LeadCareFormProps {
  lead: WebsiteLead;
  ready: boolean;
  saving: boolean;
  setSaving: (saving: boolean) => void;
  onSaved: (lead: WebsiteLead) => void;
  onCreate?: () => void;
}

export default function LeadCareForm({
  lead,
  ready,
  saving,
  setSaving,
  onSaved,
  onCreate,
}: LeadCareFormProps) {
  const { t } = useTranslation();
  const [status, setStatus] = useState(lead.status);
  const [note, setNote] = useState(lead.note ?? "");
  const [feedback, setFeedback] = useState<
    "saved" | "saveError" | "panel.conflict" | null
  >(null);
  const changed = status !== lead.status || note !== (lead.note ?? "");

  const save = async () => {
    if (saving || !changed) return;
    setSaving(true);
    setFeedback(null);
    try {
      const updated = await updateWebsiteLead(lead.id, {
        status,
        note,
        expected_revision: lead.revision,
      });
      onSaved(updated);
      setStatus(updated.status);
      setNote(updated.note ?? "");
      setFeedback("saved");
    } catch (reason) {
      setFeedback(
        reason instanceof ApiServiceError && reason.status === 409
          ? "panel.conflict"
          : "saveError",
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        void save();
      }}
      className="space-y-4 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900"
    >
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="text-base font-semibold">
          {t("websiteLeads.panel.care")}
        </h3>
        <select
          aria-label={t("websiteLeads.careStatus")}
          value={status}
          disabled={saving}
          onChange={(event) => {
            setStatus(event.target.value as WebsiteLeadStatus);
            setFeedback(null);
          }}
          className="h-11 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-800 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 focus:outline-none dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
        >
          {[
            "NEW",
            "IN_PROGRESS",
            "COMPLETED",
            ...(ready || lead.status === "NO_INTEREST" ? ["NO_INTEREST"] : []),
          ].map((value) => (
            <option key={value} value={value}>
              {t(`websiteLeads.status.${value}`)}
            </option>
          ))}
        </select>
      </div>
      <div>
        <Label htmlFor="website-lead-note">{t("websiteLeads.note")}</Label>
        <TextArea
          id="website-lead-note"
          value={note}
          maxLength={5000}
          rows={3}
          disabled={saving}
          placeholder={t("websiteLeads.notePlaceholder")}
          onChange={(value) => {
            setNote(value);
            setFeedback(null);
          }}
        />
      </div>
      {feedback && (
        <p
          role={feedback === "saved" ? "status" : "alert"}
          className={
            feedback === "saved"
              ? "text-sm text-success-600 dark:text-success-400"
              : "text-sm text-error-600 dark:text-error-400"
          }
        >
          {t(`websiteLeads.${feedback}`)}
        </p>
      )}
      <div className="flex flex-wrap items-center gap-2">
        {onCreate && status !== "NO_INTEREST" && (
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={saving}
            onClick={onCreate}
            startIcon={<UserCircleIcon aria-hidden="true" className="size-5" />}
          >
            {t("websiteLeads.panel.create")}
          </Button>
        )}
        <Button
          type="submit"
          size="sm"
          className="ms-auto"
          disabled={saving || !changed}
        >
          {t(saving ? "websiteLeads.saving" : "websiteLeads.save")}
        </Button>
      </div>
    </form>
  );
}
