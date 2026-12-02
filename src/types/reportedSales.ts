export interface ReportedSalesIssue {
  report_id: number;
  item_id: number;
  date: string;
  reason:
    | "product_quantity"
    | "number"
    | "currency"
    | "cumulative"
    | "scope"
    | "date"
    | "duplicate_order"
    | "conflicting_totals"
    | "mixed_units";
  quote: string;
}
export interface ReportedSalesMetric {
  status: "confirmed" | "needs_confirmation" | "not_reported";
  value: string | null;
  unit: string | null;
  source_report_count: number;
  breakdown: { unit: string; value: string }[];
  issues: ReportedSalesIssue[];
}
export interface ReportedSalesTotals {
  version: string;
  report_count: number;
  revenue: ReportedSalesMetric;
  quantity: ReportedSalesMetric;
}
