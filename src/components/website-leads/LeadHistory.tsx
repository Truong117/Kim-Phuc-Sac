import ComponentCard from "@/components/common/ComponentCard";
import type { WebsiteLead, WebsiteLeadEvent } from "@/types/websiteLeads";
import { formatLeadTime } from "@/utils/websiteLeads";
import { useTranslation } from "react-i18next";

export default function LeadHistory({ lead }: { lead: WebsiteLead }) {
  const { t } = useTranslation();
  const eventTitle = (event: WebsiteLeadEvent) => {
    switch (event.action) {
      case "ASSIGNED":
        return event.assignee_name
          ? t("websiteLeads.panel.assignedTo", { name: event.assignee_name })
          : t("websiteLeads.panel.assignTitle");
      case "LINKED":
        return t("websiteLeads.panel.linkedEvent");
      case "UPDATED":
        return event.status
          ? t(`websiteLeads.status.${event.status}`)
          : t("websiteLeads.panel.care");
    }
  };

  const records = [
    ...(lead.history ?? []).map((event) => ({
      title: eventTitle(event),
      time: event.created_at,
      actor: event.actor_name,
      note: event.note,
    })),
    {
      title: t("websiteLeads.panel.received"),
      time: lead.submitted_at ?? lead.created_at,
      actor: null,
      note: null,
    },
  ];

  return (
    <ComponentCard compact title={t("websiteLeads.panel.history")}>
      <ol className="custom-scrollbar max-h-80 overflow-y-auto pe-2">
        {records.map((entry, index) => (
          <li key={`${entry.time}-${index}`} className="flex gap-3">
            <span
              aria-hidden="true"
              className="mt-1.5 flex shrink-0 flex-col items-center gap-1"
            >
              <span className="size-2 rounded-full bg-brand-500 dark:bg-brand-400" />
              {index !== records.length - 1 && (
                <span className="w-px flex-1 bg-gray-200 dark:bg-gray-700" />
              )}
            </span>
            <div className="min-w-0 flex-1 pb-3">
              <p className="font-medium">{entry.title}</p>
              <p className="mt-0.5 text-theme-xs text-gray-500 dark:text-gray-400">
                {entry.actor && <>{entry.actor} · </>}
                <time dateTime={entry.time}>{formatLeadTime(entry.time)}</time>
              </p>
              {entry.note && (
                <p className="mt-1 leading-5 whitespace-pre-wrap text-gray-600 dark:text-gray-300">
                  {entry.note}
                </p>
              )}
            </div>
          </li>
        ))}
      </ol>
    </ComponentCard>
  );
}
