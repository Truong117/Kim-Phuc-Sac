import ComponentCard from "@/components/common/ComponentCard";
import Label from "@/components/form/Label";
import TextArea from "@/components/form/input/TextArea";
import Button from "@/components/ui/button/Button";
import { updateWebsiteLead } from "@/services/websiteLeadService";
import type { WebsiteLead, WebsiteLeadStatus } from "@/types/websiteLeads";
import { useState } from "react";
import { useTranslation } from "react-i18next";

export default function LeadCareForm({
  lead,
  onSaved,
}: {
  lead: WebsiteLead;
  onSaved: (lead: WebsiteLead) => void;
}) {
  const { t } = useTranslation();
  const [status, setStatus] = useState(lead.status);
  const [note, setNote] = useState(lead.note ?? "");
  const [saving, setSaving] = useState(false);
  const [feedback, setFeedback] = useState<"success" | "error" | null>(null);
  const changed = status !== lead.status || note !== (lead.note ?? "");

  const save = async () => {
    if (saving || !changed) return;
    setSaving(true);
    setFeedback(null);
    try {
      const updated = await updateWebsiteLead(lead.id, { status, note });
      onSaved(updated);
      setStatus(updated.status);
      setNote(updated.note ?? "");
      setFeedback("success");
    } catch {
      setFeedback("error");
    } finally {
      setSaving(false);
    }
  };

  return (
    <ComponentCard
      title={t("websiteLeads.careTitle")}
      desc={t("websiteLeads.careDescription")}
    >
      <form
        onSubmit={(event) => {
          event.preventDefault();
          void save();
        }}
        className="space-y-5"
      >
        <div>
          <Label htmlFor="website-lead-status">
            {t("websiteLeads.careStatus")}
          </Label>
          <select
            id="website-lead-status"
            value={status}
            disabled={saving}
            onChange={(event) => {
              setStatus(event.target.value as WebsiteLeadStatus);
              setFeedback(null);
            }}
            className="w-full rounded-lg border border-gray-300 bg-white px-4 py-3 text-sm text-gray-800 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 focus:outline-none dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
          >
            {(["NEW", "IN_PROGRESS", "COMPLETED"] as const).map((value) => (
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
            rows={5}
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
            role={feedback === "error" ? "alert" : "status"}
            className={
              feedback === "error"
                ? "text-sm text-error-600 dark:text-error-400"
                : "text-sm text-success-600 dark:text-success-400"
            }
          >
            {t(`websiteLeads.${feedback === "error" ? "saveError" : "saved"}`)}
          </p>
        )}
        <Button type="submit" disabled={saving || !changed}>
          {t(saving ? "websiteLeads.saving" : "websiteLeads.save")}
        </Button>
      </form>
    </ComponentCard>
  );
}
