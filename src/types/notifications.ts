export type UserNotification = {
  id: number;
  type:
    | "REPORT_COMMENT"
    | "TASK_ASSIGNED"
    | "TASK_REASSIGNED"
    | "WEBSITE_CONSULTATION";
  title: string;
  message: string;
  actor: { id: number; name: string } | null;
  reference: { type: "DAILY_REPORT" | "TASK" | "WEBSITE_LEAD"; id: number };
  is_read: boolean;
  read_at: string | null;
  created_at: string;
};

export type NotificationListResponse = {
  data: UserNotification[];
  unread_count: number;
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
};

export type MarkAllNotificationsReadResponse = {
  data: { marked_read_count: number };
};
