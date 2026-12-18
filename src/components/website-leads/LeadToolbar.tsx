import { useEffect } from "react";
import { useTranslation } from "react-i18next";
import Input from "@/components/form/input/InputField";
import { SearchIcon } from "@/icons";
import type { LeadFilters } from "@/services/websiteLeadService";
import type {
  WebsiteLeadCapabilities,
  WebsiteLeadStatus,
} from "@/types/websiteLeads";

const selectClass =
  "h-11 min-w-0 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-800 outline-hidden focus:ring-2 focus:ring-kps-primary/40 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200";

export default function LeadToolbar({
  capabilities,
  filters,
  onChange,
  search,
  setSearch,
}: {
  search: string;
  setSearch: (value: string) => void;
  capabilities: WebsiteLeadCapabilities;
  filters: LeadFilters;
  onChange: (filters: LeadFilters) => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "websiteLeads" });
  useEffect(() => {
    if (search.trim() === (filters.q ?? "")) return;
    const timer = window.setTimeout(
      () => onChange({ ...filters, q: search.trim() }),
      350,
    );
    return () => window.clearTimeout(timer);
  }, [search, filters, onChange]);
  const statuses: WebsiteLeadStatus[] = ["NEW", "IN_PROGRESS", "COMPLETED"];
  if (capabilities.workflow_ready) statuses.push("NO_INTEREST");
  return (
    <form
      role="search"
      className="flex flex-wrap gap-2.5 rounded-2xl border border-gray-200 bg-white p-3 sm:px-5 dark:border-gray-800 dark:bg-gray-900"
      onSubmit={(e) => {
        e.preventDefault();
        onChange({ ...filters, q: search.trim() });
      }}
    >
      <div className="relative min-w-0 flex-1 basis-full md:basis-64">
        <Input
          type="search"
          className="ps-10!"
          maxLength={200}
          aria-label={t("search")}
          placeholder={t("search")}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <SearchIcon
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 fill-gray-500 dark:fill-gray-400"
          aria-hidden="true"
        />
      </div>
      <select
        aria-label={t("statusFilter")}
        className={selectClass + " flex-1 md:max-w-48"}
        value={filters.status ?? ""}
        onChange={(e) =>
          onChange({
            ...filters,
            status: (e.target.value || undefined) as
              WebsiteLeadStatus | undefined,
          })
        }
      >
        <option value="">{t("allStatuses")}</option>
        {statuses.map((status) => (
          <option key={status} value={status}>
            {t("status." + status)}
          </option>
        ))}
      </select>
      {capabilities.can_manage && (
        <select
          aria-label={t("ownerFilter")}
          className={selectClass + " flex-1 md:max-w-52"}
          value={filters.assignee_id ?? ""}
          onChange={(e) =>
            onChange({
              ...filters,
              assignee_id:
                e.target.value === "" ? undefined : Number(e.target.value),
            })
          }
        >
          <option value="">{t("assignee")}</option>
          <option value="0">{t("withoutOwner")}</option>
          {capabilities.assignees?.map((owner) => (
            <option value={owner.id} key={owner.id}>
              {owner.name}
            </option>
          ))}
        </select>
      )}
    </form>
  );
}
