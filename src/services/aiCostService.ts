import { apiRequest } from "@/services/apiClient";
import type { AiCostData, AiCostFilters } from "@/types/aiCosts";

export async function getAiCosts(filters: AiCostFilters, signal?: AbortSignal) {
  const query = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== "") query.set(key, String(value));
  });
  const response = await apiRequest<{ data: AiCostData }>(
    `/api/ai/costs?${query}`,
    { signal },
  );
  return response.data;
}
