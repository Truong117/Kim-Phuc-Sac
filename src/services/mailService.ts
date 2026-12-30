import { apiRequest } from "./apiClient";

export interface MailCapabilities {
  can_view: boolean;
  can_configure: boolean;
}
export interface MailHistoryEntry {
  id: string;
  recipient_user_id: string;
  created_by: string;
  recipient_email: string;
  subject?: string;
  kind: string;
  status: string;
  error_code: string | null;
  created_at: string;
  accepted_at: string | null;
  audit?: {
    source: "automatic" | "manual" | "requested" | "unknown";
    source_detail:
      | "company_report"
      | "personal_weekly_report"
      | "report_reminder"
      | "reminder_test"
      | "ai_cost_alert"
      | "facebook_sampling_alert"
      | "verification"
      | "connection_test"
      | "compose"
      | "unknown";
    created_by_name: string | null;
    recipient_name: string | null;
    period: {
      kind: "daily" | "weekly";
      start_date: string;
      end_date: string;
    } | null;
    scheduled_at: string | null;
    expires_at: string | null;
    started_at: string | null;
    updated_at: string;
    attempts: number;
  };
}
export interface MailStatus {
  data: {
    enabled: boolean;
    configured: boolean;
    schema_ready: boolean;
    send_enabled: boolean;
    expected_email: string;
    status: string;
    email: string | null;
    connected_at: string | null;
    from_name: string;
    history: MailHistoryEntry[];
  };
  actions: { can_configure: boolean };
}
export interface MailRecipient {
  id: string;
  name: string;
  email: string;
  department: string | null;
  reminder_test_allowed?: boolean;
  test_allowed: boolean;
  send_allowed: boolean;
}
export const getMailCapabilities = (signal?: AbortSignal) =>
  apiRequest<MailCapabilities>("/api/integrations/mail/capabilities", {
    signal,
  });
export const getMailStatus = (signal?: AbortSignal) =>
  apiRequest<MailStatus>("/api/integrations/mail", { signal });
export const getMailRecipients = (signal?: AbortSignal) =>
  apiRequest<{ data: MailRecipient[] }>("/api/integrations/mail/recipients", {
    signal,
  });
export const connectGmail = () =>
  apiRequest<{ authorization_url: string }>("/api/integrations/mail/connect", {
    method: "POST",
  });
export const disconnectGmail = () =>
  apiRequest<void>("/api/integrations/mail/connection", { method: "DELETE" });
export const sendMailTest = (recipientId: string, requestKey: string) =>
  apiRequest<{ data: MailHistoryEntry }>("/api/integrations/mail/test", {
    method: "POST",
    body: JSON.stringify({
      recipient_user_id: Number(recipientId),
      request_key: requestKey,
    }),
  });

export const queueMailTests = (
  recipients: { recipient_user_id: number; request_key: string }[],
) =>
  apiRequest<{ data: MailHistoryEntry[] }>("/api/integrations/mail/tests", {
    method: "POST",
    body: JSON.stringify({ recipients }),
  });
export const processMailTest = (id: string) =>
  apiRequest<{ data: MailHistoryEntry }>(
    `/api/integrations/mail/tests/${encodeURIComponent(id)}/process`,
    { method: "POST" },
  );

export const INTERNAL_MAIL_LAYOUT = "readable_v1";
export const previewMailMessage = (
  subject: string,
  body: string,
  signal?: AbortSignal,
) =>
  apiRequest<{ data: { html: string; layout: string } }>(
    "/api/integrations/mail/messages/preview",
    {
      method: "POST",
      signal,
      body: JSON.stringify({ subject, body, layout: INTERNAL_MAIL_LAYOUT }),
    },
  );

export const queueMailMessages = (
  recipients: { recipient_user_id: number; request_key: string }[],
  subject: string,
  body: string,
) =>
  apiRequest<{ data: MailHistoryEntry[] }>("/api/integrations/mail/messages", {
    method: "POST",
    body: JSON.stringify({
      recipients,
      subject,
      body,
      layout: INTERNAL_MAIL_LAYOUT,
    }),
  });
export const processMailMessage = (id: string) =>
  apiRequest<{ data: MailHistoryEntry }>(
    `/api/integrations/mail/messages/${encodeURIComponent(id)}/process`,
    { method: "POST" },
  );

export const readMailStatuses = (requestKeys: string[], signal?: AbortSignal) =>
  apiRequest<{
    data: (MailHistoryEntry & { request_key: string })[];
    missing_request_keys: string[];
  }>("/api/integrations/mail/messages/status", {
    method: "POST",
    signal,
    body: JSON.stringify({ request_keys: requestKeys }),
  });
export const readMailContent = (id: string, signal?: AbortSignal) =>
  apiRequest<{ data: { subject: string; body: string } }>(
    `/api/integrations/mail/messages/${encodeURIComponent(id)}/content`,
    { signal },
  );

export interface ReminderTestPreview {
  subject: string;
  body: string;
  fingerprint: string;
}
export const getReminderTestPreview = () =>
  apiRequest<{ data: ReminderTestPreview }>(
    "/api/integrations/mail/reminder-tests/preview",
  );
export const sendReminderTest = (
  recipientId: string,
  requestKey: string,
  fingerprint: string,
) =>
  apiRequest<{ data: MailHistoryEntry }>(
    "/api/integrations/mail/reminder-tests",
    {
      method: "POST",
      body: JSON.stringify({
        recipient_user_id: Number(recipientId),
        request_key: requestKey,
        preview_fingerprint: fingerprint,
      }),
    },
  );
export const getReminderTestStatus = (key: string) =>
  apiRequest<{ data: MailHistoryEntry }>(
    `/api/integrations/mail/reminder-tests/${encodeURIComponent(key)}`,
  );
export const processReminderTest = (id: string) =>
  apiRequest<{ data: MailHistoryEntry }>(
    `/api/integrations/mail/reminder-tests/${encodeURIComponent(id)}/process`,
    { method: "POST" },
  );
