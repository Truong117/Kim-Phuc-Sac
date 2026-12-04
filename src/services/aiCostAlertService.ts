import { apiRequest } from "@/services/apiClient";

export type AiCostAlertSettings = {
  enabled: boolean;
  spike_min_usd: string;
  spike_multiplier: number;
  low_balance_usd: string;
  critical_balance_usd: string;
};
export type AiCostAlertData = {
  schema_ready: boolean;
  scheduler_mode: string;
  settings: AiCostAlertSettings;
  last_checked_at: string | null;
  last_error: string | null;
  recipients: { id: number; name: string; email: string }[];
  balance: null | {
    checkpoint_id: number;
    checkpoint_microusd: number;
    spent_since_microusd: number;
    uncertain_microusd: number;
    remaining_microusd: number;
    reserved_microusd: number;
    available_microusd: number;
    recorded_at: string;
    stale: boolean;
  };
  checkpoints: {
    id: number;
    balance_microusd: number;
    recorded_at: string;
    note: string | null;
  }[];
  alerts: {
    id: number;
    kind: string;
    subject: string;
    created_at: string;
    recipients: number;
    accepted: number;
    attention: number;
  }[];
};
const root = "/api/ai/cost-alerts";
export async function readAiCostAlerts(signal?: AbortSignal) {
  return (await apiRequest<{ data: AiCostAlertData }>(root, { signal })).data;
}
export async function saveAiCostAlerts(
  settings: AiCostAlertSettings,
  signal?: AbortSignal,
) {
  return (
    await apiRequest<{ data: AiCostAlertData }>(root, {
      method: "PATCH",
      body: JSON.stringify(settings),
      signal,
    })
  ).data;
}
export async function saveAiBalanceCheckpoint(
  input: { balance_usd: string; note: string; request_key: string },
  signal?: AbortSignal,
) {
  return (
    await apiRequest<{ data: AiCostAlertData }>(root + "/checkpoints", {
      method: "POST",
      body: JSON.stringify(input),
      signal,
    })
  ).data;
}
