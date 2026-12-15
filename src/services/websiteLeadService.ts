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

export const getWebsiteLeads = (page: number, signal?: AbortSignal) =>
  apiRequest<WebsiteLeadListResponse>(`${root}?page=${page}`, { signal });

export const getWebsiteLead = async (id: number, signal?: AbortSignal) =>
  (await apiRequest<{ data: WebsiteLead }>(`${root}/${id}`, { signal })).data;

export const updateWebsiteLead = async (
  id: number,
  payload: { status: WebsiteLeadStatus; note: string },
) =>
  (
    await apiRequest<{ data: WebsiteLead }>(`${root}/${id}`, {
      method: "PATCH",
      body: JSON.stringify(payload),
    })
  ).data;
