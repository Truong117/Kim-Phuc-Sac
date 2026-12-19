import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link, useNavigate, useParams } from "react-router";
import LeadDetail from "@/components/website-leads/LeadDetail";
import LeadList from "@/components/website-leads/LeadList";
import LeadToolbar from "@/components/website-leads/LeadToolbar";
import { useCustomerSplitView } from "@/hooks/useCustomerSplitView";
import {
  getWebsiteLeads,
  type LeadFilters,
} from "@/services/websiteLeadService";
import type {
  WebsiteLeadCapabilities,
  WebsiteLeadListResponse,
} from "@/types/websiteLeads";

export default function WebsiteLeads({
  capabilities,
  onNewCount,
}: {
  capabilities: WebsiteLeadCapabilities;
  onNewCount: (count: number) => void;
}) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { id } = useParams();
  const split = useCustomerSplitView();
  const [filters, setFilters] = useState<LeadFilters>({});
  const [page, setPage] = useState(1);
  const [version, setVersion] = useState(0);
  const [detailVersion, setDetailVersion] = useState(0);
  const [search, setSearch] = useState("");
  const [response, setResponse] = useState<WebsiteLeadListResponse | null>();
  const [loading, setLoading] = useState(true);
  const showList = split || !id;
  const selectedId = id
    ? Number(id)
    : split
      ? response?.data[0]?.id
      : undefined;

  useEffect(() => {
    const controller = new AbortController();
    void getWebsiteLeads(page, controller.signal, filters)
      .then((value) => {
        if (controller.signal.aborted) return;
        if (value.meta.new_count !== undefined)
          onNewCount(value.meta.new_count);
        if (page > value.meta.last_page && value.meta.last_page > 0) {
          setPage(value.meta.last_page);
          return;
        }
        setResponse(value);
        setLoading(false);
      })
      .catch(() => {
        if (controller.signal.aborted) return;
        setResponse(null);
        setLoading(false);
      });
    return () => controller.abort();
  }, [filters, page, version, onNewCount]);

  const changeList = (next: LeadFilters, nextPage = 1) => {
    if (id) void navigate("/website-leads", { replace: true });
    setFilters(next);
    setPage(nextPage);
    setLoading(true);
    setResponse(undefined);
    setVersion((v) => v + 1);
  };
  const refresh = () => {
    setLoading(true);
    setVersion((v) => v + 1);
  };
  return (
    <div className="space-y-4">
      {showList ? (
        <LeadToolbar
          capabilities={capabilities}
          filters={filters}
          onChange={changeList}
          search={search}
          setSearch={setSearch}
        />
      ) : (
        <Link
          to="/website-leads"
          className="inline-flex min-h-11 items-center text-sm font-medium text-kps-primary dark:text-brand-200"
        >
          {t("websiteLeads.back")}
        </Link>
      )}
      <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
        {showList && (
          <LeadList
            response={response}
            selectedId={selectedId}
            manager={capabilities.can_manage}
            loading={loading}
            onRefresh={() => {
              refresh();
              setDetailVersion((v) => v + 1);
            }}
            onPage={(p) => changeList(filters, p)}
            onClear={
              filters.q || filters.status || filters.assignee_id !== undefined
                ? () => {
                    setSearch("");
                    changeList({});
                  }
                : undefined
            }
          />
        )}
        {selectedId !== undefined &&
          (Number.isSafeInteger(selectedId) &&
          selectedId > 0 &&
          (!id || String(selectedId) === id) ? (
            <LeadDetail
              key={selectedId + "-" + detailVersion}
              id={selectedId}
              capabilities={capabilities}
              onSaved={refresh}
            />
          ) : (
            <p
              role="alert"
              className="text-sm text-gray-600 dark:text-gray-400"
            >
              {t("websiteLeads.notFound")}
            </p>
          ))}
      </div>
    </div>
  );
}
