export type WebsiteLeadStatus =
  "NEW" | "IN_PROGRESS" | "COMPLETED" | "NO_INTEREST";

export type WebsiteLeadAssignee = {
  id: number;
  name: string;
  email: string;
  mail_eligible?: boolean;
};
export type WebsiteLeadCustomer = { id: number; name: string; code: string };
export type WebsiteLeadEvent = {
  action: "ASSIGNED" | "UPDATED" | "LINKED";
  actor_name: string | null;
  created_at: string;
  status?: WebsiteLeadStatus | null;
  note?: string | null;
  assignee_name?: string | null;
  customer_id?: number | null;
};
export type WebsiteLeadCrm = {
  can_create: boolean;
  customer: WebsiteLeadCustomer | null;
  matches: (WebsiteLeadCustomer & { can_link: boolean })[];
  blocked: boolean;
};

export type WebsiteLead = {
  id: number;
  code: string;
  name: string;
  phone: string;
  product_name: string;
  source: string;
  assignee: WebsiteLeadAssignee | null;
  revision?: number;
  history?: WebsiteLeadEvent[];
  crm?: WebsiteLeadCrm;
  status: WebsiteLeadStatus;
  note: string | null;
  created_at: string;
  submitted_at?: string;
  is_test: boolean;
  mail_status: string;
  detail_url: string | null;
};

export type WebsiteLeadCapabilities = {
  workflow_ready?: boolean;
  assignees?: WebsiteLeadAssignee[];
  new_count?: number;
  enabled: boolean;
  can_view: boolean;
  can_manage: boolean;
  can_receive: boolean;
};

export type WebsiteLeadListResponse = {
  data: WebsiteLead[];
  meta: {
    new_count?: number;
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
  };
};
