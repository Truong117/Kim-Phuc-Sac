export type AutomationKind = "daily" | "weekly";
export type AutomationAiStatus =
  | "pending"
  | "waiting_daily"
  | "running"
  | "completed"
  | "partial"
  | "failed"
  | "empty"
  | "unknown";
export type AutomationMailStatus =
  | "not_due"
  | "waiting"
  | "pending"
  | "accepted"
  | "attention"
  | "expired"
  | "no_data";
export interface AutomationFiltersValue {
  start_date: string;
  end_date: string;
  kind: "all" | AutomationKind;
  ai_status: "all" | AutomationAiStatus;
  mail_status: "all" | AutomationMailStatus;
}
export interface AutomationPageMeta {
  total: number;
  page: number;
  last_page: number;
  per_page: number;
}
export interface AutomationCounts {
  total: number;
  accepted: number;
  pending: number;
  skipped: number;
  attention: number;
}
export interface AutomationCycle {
  id: number;
  kind: AutomationKind;
  start_date: string;
  end_date: string;
  actor: { id: string; name: string | null };
  analysis_id: number | null;
  ai_status: AutomationAiStatus;
  mail_status: AutomationMailStatus;
  mail_analysis_id: number | null;
  mail_frozen_at: string | null;
  error_code: string | null;
  company: AutomationCounts;
  personal: AutomationCounts | null;
  due_at: string | null;
  mail_due_at: string | null;
  expires_at: string;
  source_closes_at: string | null;
  next_check_at: string | null;
  finalized_at: string | null;
  updated_at: string | null;
}
export interface AutomationPage {
  schema_ready: boolean;
  personal_schema_ready: boolean;
  as_of: string;
  timezone: string;
  automation_enabled: boolean;
  company_mail_enabled: boolean;
  personal_mail_enabled: boolean;
  scheduler_mode: string;
  cycles: AutomationCycle[];
  summary: {
    total: number;
    ai_attention: number;
    mail_attention: number;
    expired: number;
  };
  meta: AutomationPageMeta;
}
export interface AutomationRecipient {
  id: number;
  user_id: string;
  name: string | null;
  email: string | null;
  email_source: "snapshot" | "current";
  status: string;
  error_code: string | null;
  message_id: string | null;
  created_at: string | null;
  updated_at: string | null;
  accepted_at: string | null;
  started_at: string | null;
}
export interface AutomationRecipientsPage {
  schema_ready: boolean;
  as_of?: string;
  recipients: AutomationRecipient[];
  meta: AutomationPageMeta;
}
