import Label from "@/components/form/Label";
import Input from "@/components/form/input/InputField";
import Button from "@/components/ui/button/Button";
import { Modal } from "@/components/ui/modal";
import { ApiServiceError } from "@/services/apiClient";
import {
  assignWebsiteLead,
  linkWebsiteLeadCustomer,
} from "@/services/websiteLeadService";
import type {
  WebsiteLead,
  WebsiteLeadAssignee,
  WebsiteLeadCustomer,
} from "@/types/websiteLeads";
import { useState } from "react";
import { useTranslation } from "react-i18next";

export type LeadAction =
  | { kind: "assign" }
  | { kind: "link"; customer: WebsiteLeadCustomer }
  | { kind: "create" };

interface LeadActionModalProps {
  action: LeadAction;
  lead: WebsiteLead;
  assignees: WebsiteLeadAssignee[];
  onClose: () => void;
  onSaved: (lead: WebsiteLead) => void;
}

const labels = {
  assign: { title: "assignTitle", submit: "confirm" },
  link: { title: "linkTitle", submit: "linkConfirm" },
  create: { title: "create", submit: "createConfirm" },
};

function messageKey(reason: unknown, action: LeadAction) {
  if (reason instanceof ApiServiceError) {
    if (
      reason.code === "LEAD_MAIL_RECIPIENT_REQUIRED" ||
      reason.message === "LEAD_MAIL_RECIPIENT_REQUIRED"
    )
      return "mailRecipientRequired";
    if (
      reason.code === "LEAD_MAIL_PENDING" ||
      reason.message === "LEAD_MAIL_PENDING"
    )
      return "mailPending";
    if (reason.status === 409) return "conflict";
    if (reason.status === 422)
      return action.kind === "assign" ? "ineligible" : "checkCustomer";
  }
  return "actionError";
}

export default function LeadActionModal({
  action,
  lead,
  assignees,
  onClose,
  onSaved,
}: LeadActionModalProps) {
  const { t } = useTranslation();
  const [assignee, setAssignee] = useState("");
  const [name, setName] = useState(lead.name);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const waiting = lead.mail_status.toLowerCase() === "waiting_assignment";
  const choices = assignees.filter(
    (user) =>
      user.id !== lead.assignee?.id &&
      (!waiting || user.mail_eligible !== false),
  );
  const invalid =
    action.kind === "assign"
      ? !assignee
      : action.kind === "create" && !name.trim();

  const confirm = async () => {
    if (saving || invalid) return;
    setSaving(true);
    setError(null);
    try {
      const updated =
        action.kind === "assign"
          ? await assignWebsiteLead(lead.id, {
              assignee_user_id: Number(assignee),
              expected_revision: lead.revision,
            })
          : await linkWebsiteLeadCustomer(lead.id, {
              ...(action.kind === "link"
                ? { customer_id: action.customer.id }
                : { name: name.trim() }),
              expected_revision: lead.revision,
            });
      onClose();
      onSaved(updated);
    } catch (reason) {
      setError(messageKey(reason, action));
      setSaving(false);
    }
  };

  return (
    <Modal
      isOpen
      aboveNavigation
      ariaLabelledBy="lead-action-title"
      onClose={() => {
        if (!saving) onClose();
      }}
      showCloseButton={false}
      className="mx-4 max-h-[90dvh] max-w-md overflow-y-auto p-5 sm:p-6"
    >
      <form
        className="space-y-5 text-sm wrap-anywhere text-gray-800 dark:text-gray-200"
        onSubmit={(event) => {
          event.preventDefault();
          void confirm();
        }}
      >
        <div>
          <h3 id="lead-action-title" className="text-lg font-semibold">
            {t(`websiteLeads.panel.${labels[action.kind].title}`)}
          </h3>
          <p className="mt-1 text-gray-500 dark:text-gray-400">
            {lead.code} ·{" "}
            {action.kind === "create"
              ? t("websiteLeads.panel.source")
              : `${lead.name} · ${lead.phone}`}
          </p>
        </div>
        {action.kind === "assign" ? (
          <div>
            <Label htmlFor="lead-owner">
              {t("websiteLeads.panel.nextOwner")}
            </Label>
            <select
              id="lead-owner"
              required
              disabled={saving || !choices.length}
              className="h-11 w-full rounded-lg border border-gray-300 bg-white px-3 focus:border-brand-500 focus:outline-none dark:border-gray-700 dark:bg-gray-900"
              value={assignee}
              onChange={(event) => {
                setAssignee(event.target.value);
                setError(null);
              }}
            >
              <option value="">{t("websiteLeads.panel.chooseOwner")}</option>
              {choices.map((user) => (
                <option key={user.id} value={user.id}>
                  {user.name} · {user.email}
                </option>
              ))}
            </select>
            {!choices.length && (
              <p className="mt-2 text-warning-700 dark:text-warning-400">
                {t("websiteLeads.panel.noOwner")}
              </p>
            )}
            {waiting && (
              <p className="mt-2 text-theme-xs text-gray-500 dark:text-gray-400">
                {t("websiteLeads.panel.mailRecipientRequired")}
              </p>
            )}
          </div>
        ) : action.kind === "create" ? (
          <>
            <div>
              <Label htmlFor="lead-customer-name">
                {t("websiteLeads.panel.fullName")}
              </Label>
              <Input
                id="lead-customer-name"
                value={name}
                required
                maxLength={200}
                disabled={saving}
                onChange={(event) => {
                  setName(event.target.value);
                  setError(null);
                }}
              />
            </div>
            <div>
              <Label htmlFor="lead-customer-phone">
                {t("websiteLeads.phone")}
              </Label>
              <Input
                id="lead-customer-phone"
                type="tel"
                value={lead.phone}
                readOnly
              />
            </div>
            <div>
              <p className="mb-1 text-gray-500 dark:text-gray-400">
                {t("websiteLeads.assignee")}
              </p>
              {lead.assignee?.name}
            </div>
          </>
        ) : (
          <>
            <p className="rounded-lg bg-brand-50 p-3 font-medium dark:bg-brand-500/10">
              {action.customer.name} · {action.customer.code}
            </p>
            <p>{t("websiteLeads.panel.linkQuestion")}</p>
          </>
        )}
        {error && (
          <p role="alert" className="text-error-600 dark:text-error-400">
            {t(`websiteLeads.panel.${error}`)}
          </p>
        )}
        <div className="flex flex-wrap justify-end gap-2">
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={saving}
            onClick={onClose}
          >
            {t("websiteLeads.panel.cancel")}
          </Button>
          <Button type="submit" size="sm" disabled={saving || invalid}>
            {t(
              saving
                ? "websiteLeads.saving"
                : `websiteLeads.panel.${labels[action.kind].submit}`,
            )}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
