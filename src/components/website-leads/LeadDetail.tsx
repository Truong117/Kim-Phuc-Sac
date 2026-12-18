import ComponentCard from "@/components/common/ComponentCard";
import Button from "@/components/ui/button/Button";
import { useModal } from "@/hooks/useModal";
import { ApiServiceError } from "@/services/apiClient";
import { getWebsiteLead } from "@/services/websiteLeadService";
import type {
  WebsiteLead,
  WebsiteLeadCapabilities,
} from "@/types/websiteLeads";
import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import LeadActionModal, { type LeadAction } from "./LeadActionModal";
import LeadCareForm from "./LeadCareForm";
import LeadHistory from "./LeadHistory";
import LeadOverview from "./LeadOverview";

interface LeadDetailProps {
  id: number;
  capabilities: WebsiteLeadCapabilities;
  onSaved: (lead: WebsiteLead) => void;
}

export default function LeadDetail({
  id,
  capabilities,
  onSaved,
}: LeadDetailProps) {
  const { t } = useTranslation();
  const [lead, setLead] = useState<WebsiteLead | null>(null);
  const [error, setError] = useState<"notFound" | "loadError" | null>(null);
  const [version, setVersion] = useState(0);
  const [action, setAction] = useState<LeadAction | null>(null);
  const [saving, setSaving] = useState(false);
  const { isOpen, openModal, closeModal } = useModal();

  useEffect(() => {
    const controller = new AbortController();
    void getWebsiteLead(id, controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setLead(data);
      })
      .catch((reason: unknown) => {
        if (!controller.signal.aborted)
          setError(
            reason instanceof ApiServiceError &&
              [403, 404].includes(reason.status)
              ? "notFound"
              : "loadError",
          );
      });
    return () => controller.abort();
  }, [id, version]);

  if (error) {
    return (
      <div className="space-y-4 rounded-2xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
        <p role="alert" className="text-sm text-gray-700 dark:text-gray-300">
          {t(`websiteLeads.${error}`)}
        </p>
        {error === "loadError" && (
          <Button
            variant="outline"
            onClick={() => {
              setError(null);
              setVersion((value) => value + 1);
            }}
          >
            {t("websiteLeads.retry")}
          </Button>
        )}
      </div>
    );
  }
  if (lead?.id !== id) {
    return (
      <p
        role="status"
        className="py-10 text-center text-gray-500 dark:text-gray-400"
      >
        {t("websiteLeads.loading")}
      </p>
    );
  }

  const openAction = (next: LeadAction) => {
    setAction(next);
    openModal();
  };
  const saved = (updated: WebsiteLead) => {
    setLead(updated);
    onSaved(updated);
  };
  const editable =
    capabilities.workflow_ready !== false &&
    (capabilities.can_manage || capabilities.can_receive);
  const ready = capabilities.workflow_ready === true;
  const crm = ready ? lead.crm : undefined;

  return (
    <div className="min-w-0 space-y-4 text-sm wrap-anywhere text-gray-800 dark:text-gray-200">
      <LeadOverview
        lead={lead}
        crm={crm}
        canAssign={
          ready &&
          capabilities.can_manage &&
          !lead.history?.some((event) => event.action === "LINKED")
        }
        saving={saving}
        openAction={openAction}
      />
      {editable ? (
        <LeadCareForm
          key={lead.id}
          lead={lead}
          ready={ready}
          saving={saving}
          setSaving={setSaving}
          onSaved={saved}
          onCreate={
            crm?.can_create &&
            !crm.customer &&
            !crm.blocked &&
            !crm.matches.length &&
            lead.assignee &&
            lead.status !== "NO_INTEREST"
              ? () => openAction({ kind: "create" })
              : undefined
          }
        />
      ) : (
        <ComponentCard compact title={t("websiteLeads.careTitle")}>
          <p className="whitespace-pre-wrap">
            {lead.note || t("websiteLeads.noNote")}
          </p>
        </ComponentCard>
      )}
      <LeadHistory lead={lead} />
      {isOpen && action && (
        <LeadActionModal
          action={action}
          lead={lead}
          assignees={capabilities.assignees ?? []}
          onClose={closeModal}
          onSaved={saved}
        />
      )}
    </div>
  );
}
