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
    checkpoint_kind: AiWalletKind;
    verified_at: string | null;
    verified_balance_microusd: number | null;
    checkpoint_microusd: number;
    spent_since_microusd: number;
    uncertain_microusd: number;
    remaining_microusd: number;
    reserved_microusd: number;
    available_microusd: number;
    recorded_at: string;
    stale: boolean;
  };
  wallet_history: AiWalletHistoryPage;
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
  const data = (await apiRequest<{ data: AiCostAlertData }>(root, { signal }))
    .data;
  // During independent frontend/backend rollouts, older API versions must not crash the cost page.
  if (!data.wallet_history || !Array.isArray(data.wallet_history.entries)) {
    return {
      ...data,
      schema_ready: false,
      wallet_history: { entries: [], next_cursor: null },
    };
  }
  return data;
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

export type AiWalletKind = "topup" | "reconcile";
export type AiWalletInput = {
  kind: AiWalletKind;
  amount_usd: string;
  note: string;
  expected_checkpoint_id: number | null;
  request_key: string;
};
export type AiWalletEntry = {
  id: string;
  kind: AiWalletKind | "initial" | "charge";
  delta_microusd: number | null;
  balance_before_microusd: number | null;
  balance_after_microusd: number | null;
  occurred_at: string;
  actor_name: string | null;
  note: string | null;
  feature: string | null;
  measured: boolean | null;
};
export type AiWalletHistoryPage = {
  entries: AiWalletEntry[];
  next_cursor: string | null;
};
export async function saveAiWalletTransaction(
  input: AiWalletInput,
  signal?: AbortSignal,
) {
  return (
    await apiRequest<{ data: AiCostAlertData }>(root + "/wallet-transactions", {
      method: "POST",
      body: JSON.stringify(input),
      signal,
    })
  ).data;
}
export async function readAiWalletHistory(
  cursor: string,
  signal?: AbortSignal,
) {
  return (
    await apiRequest<{ data: AiWalletHistoryPage }>(
      root + "/wallet-history?" + new URLSearchParams({ cursor }),
      { signal },
    )
  ).data;
}
