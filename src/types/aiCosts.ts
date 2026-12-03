export type AiCostMetrics = {
  records: number;
  attempts: number;
  input_tokens: number;
  output_tokens: number;
  estimated_cost_microusd: number;
  reserved_cost_microusd: number;
  completed: number;
  failed: number;
  rejected: number;
  running: number;
  missing_usage: number;
  retried_records: number;
};
export type AiCostGroup = AiCostMetrics & { key: string };
export type AiCostFilters = {
  start_date: string;
  end_date: string;
  feature: string;
  model: string;
  page: number;
};
export type AiCostRecord = {
  id: number;
  feature: string;
  model: string;
  status: string;
  attempts: number;
  reservation_version: number;
  input_tokens: number | null;
  output_tokens: number | null;
  estimated_cost_microusd: number;
  reserved_cost_microusd: number;
  started_at: string;
  error_code: string | null;
};
export type AiCostData = {
  period: { start_date: string; end_date: string; timezone: string };
  environment: string;
  currency: "USD";
  fetched_at: string;
  summary: AiCostMetrics;
  daily: AiCostGroup[];
  features: AiCostGroup[];
  models: AiCostGroup[];
  options: { features: string[]; models: string[] };
  records: AiCostRecord[];
  pagination: {
    page: number;
    last_page: number;
    total: number;
    per_page: number;
  };
};
