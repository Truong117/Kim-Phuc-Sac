import { apiRequest } from "./apiClient";
import type {
  AutomationFiltersValue,
  AutomationPage,
  AutomationRecipientsPage,
} from "@/types/reportAutomation";

const root = "/api/integrations/mail/automation";

export const getReportAutomation = (
  filters: AutomationFiltersValue,
  page: number,
  signal?: AbortSignal,
) => {
  const params = new URLSearchParams({ ...filters, page: String(page) });
  return apiRequest<{ data: AutomationPage }>(`${root}?${params}`, { signal });
};

export const getAutomationRecipients = (
  cycleId: number,
  audience: "company" | "personal",
  page: number,
  signal?: AbortSignal,
) => {
  const params = new URLSearchParams({ audience, page: String(page) });
  return apiRequest<{ data: AutomationRecipientsPage }>(
    `${root}/${cycleId}/recipients?${params}`,
    { signal },
  );
};
