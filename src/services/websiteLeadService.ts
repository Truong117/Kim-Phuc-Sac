import { apiRequest } from "@/services/apiClient";
import type {
  WebsiteLead,
  WebsiteLeadCapabilities,
  WebsiteLeadListResponse,
  WebsiteLeadStatus,
} from "@/types/websiteLeads";

const root = "/api/website-leads";

export const websiteLeadsEnabled =
  import.meta.env.VITE_WEBSITE_LEADS_ENABLED === "true";

export const getWebsiteLeadCapabilities = async (signal?: AbortSignal) =>
  (
    await apiRequest<{ data: WebsiteLeadCapabilities }>(
      `${root}/capabilities`,
      { signal },
    )
  ).data;

export type LeadFilters = {
  q?: string;
  status?: WebsiteLeadStatus;
  assignee_id?: number;
};

export const getWebsiteLeads = (
  page: number,
  signal?: AbortSignal,
  filters: LeadFilters = {},
) => {
  const params = new URLSearchParams({ page: String(page) });
  if (filters.q) params.set("q", filters.q);
  if (filters.status) params.set("status", filters.status);
  if (filters.assignee_id !== undefined)
    params.set("assignee_id", String(filters.assignee_id));
  return apiRequest<WebsiteLeadListResponse>(`${root}?${params}`, { signal });
};

export const getWebsiteLead = async (id: number, signal?: AbortSignal) =>
  (await apiRequest<{ data: WebsiteLead }>(`${root}/${id}`, { signal })).data;

type LeadUpdate = {
  status: WebsiteLeadStatus;
  note: string;
  expected_revision?: number;
};
type LeadAssignment = { assignee_user_id: number; expected_revision?: number };

const saveWebsiteLead = async (
  id: number,
  payload: LeadUpdate | LeadAssignment,
) =>
  (
    await apiRequest<{ data: WebsiteLead }>(`${root}/${id}`, {
      method: "PATCH",
      body: JSON.stringify(payload),
    })
  ).data;

export const updateWebsiteLead = (id: number, payload: LeadUpdate) =>
  saveWebsiteLead(id, payload);

export const assignWebsiteLead = (id: number, payload: LeadAssignment) =>
  saveWebsiteLead(id, payload);

export const linkWebsiteLeadCustomer = async (
  id: number,
  payload: { customer_id?: number; name?: string; expected_revision?: number },
) =>
  (
    await apiRequest<{ data: WebsiteLead }>(`${root}/${id}/customer`, {
      method: "POST",
      body: JSON.stringify(payload),
    })
  ).data;
