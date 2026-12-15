export type WebsiteLeadStatus = "NEW" | "IN_PROGRESS" | "COMPLETED";

export type WebsiteLead = {
  id: number;
  code: string;
  name: string;
  phone: string;
  product_name: string;
  source: string;
  assignee: { id: number; name: string; email: string } | null;
  status: WebsiteLeadStatus;
  note: string | null;
  created_at: string;
  submitted_at?: string;
  is_test: boolean;
  mail_status: string;
  detail_url: string | null;
};

export type WebsiteLeadCapabilities = {
  enabled: boolean;
  can_view: boolean;
  can_manage: boolean;
  can_receive: boolean;
};

export type WebsiteLeadListResponse = {
  data: WebsiteLead[];
  meta: {
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
  };
};
