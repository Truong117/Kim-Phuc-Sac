import { useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router";
import { useTranslation } from "react-i18next";
import { useCustomerSplitView } from "@/hooks/useCustomerSplitView";
import { PlusIcon, SearchIcon } from "@/icons";
import ComponentCard from "@/components/common/ComponentCard";
import Input from "@/components/form/input/InputField";
import Button from "@/components/ui/button/Button";
import CrmCustomerDetails, {
  type CrmAction,
} from "@/components/crm/CrmCustomerDetails";
import CrmForm from "@/components/crm/CrmForm";
import CrmFollowUpReminders from "@/components/crm/CrmFollowUpReminders";
import { useModal } from "@/hooks/useModal";
import { ApiServiceError } from "@/services/apiClient";
import { dateOnlyInTimeZone, formatDateOnly } from "@/utils/dateOnly";
import {
  assignCrmCustomer,
  createCrmCustomer,
  getCrmCapabilities,
  getCrmCustomer,
  getCrmCustomers,
  recordCrmActivity,
  updateCrmOpportunity,
  type CrmCustomerDetail,
  type CrmFollowUpWindow,
  type CrmFormValues,
  type CrmOpportunity,
} from "@/services/crmService";

export default function CrmCustomers({
  withLeads,
  onLeadCompleted,
}: {
  withLeads: boolean;
  onLeadCompleted?: () => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "crm" });
  const navigate = useNavigate();
  const routeId = Number(useParams().id) || null;
  const split = useCustomerSplitView();
  const dialog = useModal();
  const [mode, setMode] = useState<{
    action: CrmAction;
    opportunity?: CrmOpportunity;
    customer?: CrmCustomerDetail;
  }>({ action: "new" });
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const [followUp, setFollowUp] = useState<CrmFollowUpWindow>();
  const [page, setPage] = useState(1);
  const [revision, setRevision] = useState(0);
  const [capabilities, setCapabilities] = useState<Awaited<
    ReturnType<typeof getCrmCapabilities>
  > | null>(null);
  const [shared, setShared] = useState(false);
  const canChooseScope = withLeads && capabilities?.prefer_assigned === true;
  const mine = canChooseScope && !shared;
  const listKey = JSON.stringify([followUp, query, page, revision, mine]);
  const [listResult, setListResult] = useState<{
    key: string;
    value: Awaited<ReturnType<typeof getCrmCustomers>> | null;
  }>();
  const list = listResult?.key === listKey ? listResult.value : undefined;
  const customerId = routeId ?? (split ? (list?.data[0]?.id ?? null) : null);
  const [detail, setDetail] = useState<CrmCustomerDetail | null>(null);
  const [error, setError] = useState("");
  const [detailError, setDetailError] = useState("");
  const [message, setMessage] = useState("");
  const selectedCustomer = detail?.id === customerId ? detail : null;

  useEffect(() => {
    const controller = new AbortController();
    getCrmCapabilities(controller.signal)
      .then((value) => {
        if (controller.signal.aborted) return;
        setCapabilities(value);
        setError("");
      })
      .catch((failure: unknown) => {
        if (!controller.signal.aborted)
          setError(
            failure instanceof ApiServiceError && failure.status === 404
              ? t("disabled")
              : t("loadError"),
          );
      });
    return () => controller.abort();
  }, [revision, t]);

  const ready = capabilities?.ready;
  const loadError = error || (ready && list === null ? t("loadError") : "");
  useEffect(() => {
    if (!ready) return;
    let lastDate = dateOnlyInTimeZone();
    const refreshAfterMidnight = () => {
      if (document.visibilityState === "hidden") return;
      const today = dateOnlyInTimeZone();
      if (today !== lastDate) {
        lastDate = today;
        setPage(1);
        setRevision((value) => value + 1);
      }
    };
    const timer = window.setInterval(refreshAfterMidnight, 60_000);
    window.addEventListener("focus", refreshAfterMidnight);
    document.addEventListener("visibilitychange", refreshAfterMidnight);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refreshAfterMidnight);
      document.removeEventListener("visibilitychange", refreshAfterMidnight);
    };
  }, [ready]);

  useEffect(() => {
    if (!ready) return;
    const controller = new AbortController();
    getCrmCustomers(query, page, controller.signal, followUp, mine)
      .then((value) => {
        if (controller.signal.aborted) return;
        if (followUp && !value.follow_up_summary) {
          setFollowUp(undefined);
          setPage(1);
          return;
        }
        if (page > value.last_page && value.last_page > 0) {
          setPage(value.last_page);
          return;
        }
        setListResult({ key: listKey, value });
      })
      .catch(() => {
        if (!controller.signal.aborted)
          setListResult({ key: listKey, value: null });
      });
    return () => controller.abort();
  }, [ready, query, page, followUp, listKey, mine]);

  useEffect(() => {
    if (!ready || customerId === null) return;
    const controller = new AbortController();
    getCrmCustomer(customerId, controller.signal)
      .then((value) => {
        if (controller.signal.aborted) return;
        setDetail(value);
        setDetailError("");
      })
      .catch((failure: unknown) => {
        if (!controller.signal.aborted) {
          setDetail(null);
          setDetailError(
            failure instanceof ApiServiceError && failure.status === 404
              ? t("notFound")
              : t("loadError"),
          );
        }
      });
    return () => controller.abort();
  }, [ready, customerId, revision, t]);

  const open = (action: CrmAction, opportunity?: CrmOpportunity) => {
    // Keep the customer and linked request revisions the user saw when opening the form.
    setMode({ action, opportunity, customer: selectedCustomer ?? undefined });
    setMessage("");
    dialog.openModal();
  };

  const showFollowUps = (group?: CrmFollowUpWindow) => {
    setFollowUp(group);
    setPage(1);
    setSearch("");
    setQuery("");
    if (customerId !== null) void navigate("/customers");
  };

  const save = async (values: CrmFormValues, requestKey: string) => {
    const customer = mode.customer;
    if (mode.action === "new") {
      const created = await createCrmCustomer(requestKey, values);
      void navigate("/customers/" + created.id);
      setPage(1);
      setQuery("");
      setSearch("");
      setFollowUp(undefined);
    } else {
      if (!customer || (values.completeLead && !onLeadCompleted)) {
        throw new ApiServiceError(409, t("leadConflict"));
      }
      if (mode.action === "assignment")
        await assignCrmCustomer(customer, requestKey, values);
      else if (mode.action === "stage" && mode.opportunity)
        await updateCrmOpportunity(customer.id, mode.opportunity, values);
      else if (mode.action !== "stage")
        await recordCrmActivity(customer.id, mode.action, requestKey, values);
    }
    dialog.closeModal();
    setRevision((value) => value + 1);
    if (values.completeLead) {
      setDetail(null);
      onLeadCompleted?.();
      setMessage(t("savedWithLead", { code: values.completeLead.code }));
      return;
    }
    setMessage(
      t(
        ["assignment", "stage"].includes(mode.action)
          ? "saved"
          : "savedActivity",
      ),
    );
  };

  return (
    <>
      <div className="space-y-4">
        {!split && routeId && (
          <Link
            to="/customers"
            className="inline-flex min-h-11 items-center text-sm font-medium text-kps-primary dark:text-brand-200"
          >
            {t("back")}
          </Link>
        )}
        {message && (
          <p
            role="status"
            className="rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-950 dark:text-success-300"
          >
            {message}
          </p>
        )}
        {loadError && (
          <div
            role="alert"
            className="flex flex-wrap items-center gap-3 text-sm text-error-600 dark:text-error-300"
          >
            {loadError}{" "}
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => setRevision((value) => value + 1)}
            >
              {t("retry")}
            </Button>
          </div>
        )}
        {!capabilities && !error && (
          <p className="text-sm text-gray-600 dark:text-gray-400">
            {t("loading")}
          </p>
        )}
        {capabilities && !ready && (
          <ComponentCard
            title={t("title")}
            desc={t(capabilities.enabled ? "pendingMigration" : "disabled")}
          >
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => setRevision((value) => value + 1)}
            >
              {t("retry")}
            </Button>
          </ComponentCard>
        )}
        {ready && (split || !routeId) && (!list || list.follow_up_summary) && (
          <CrmFollowUpReminders
            summary={list?.follow_up_summary}
            selected={followUp}
            loading={list === undefined}
            onSelect={showFollowUps}
          />
        )}
        {ready && (
          <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
            {(split || !routeId) && (
              <ComponentCard
                title={t("list")}
                desc={
                  <>
                    {list && t("listCount", { count: list.total })}
                    {canChooseScope ? (
                      <select
                        aria-label={t("scope")}
                        value={mine ? "mine" : "shared"}
                        className="ms-1.5 max-w-full rounded bg-white text-sm text-kps-primary focus-visible:outline-kps-primary dark:bg-gray-900 dark:text-brand-200"
                        onChange={(event) => {
                          setShared(event.target.value === "shared");
                          setPage(1);
                          if (routeId) void navigate("/customers");
                        }}
                      >
                        <option value="mine">{t("mine")}</option>
                        <option value="shared">{t("shared")}</option>
                      </select>
                    ) : list && withLeads ? (
                      " · " + t("company")
                    ) : null}
                  </>
                }
                action={
                  capabilities?.can_create && (
                    <Button type="button" size="sm" onClick={() => open("new")}>
                      <PlusIcon className="size-4" aria-hidden="true" />{" "}
                      {t("actions.new")}
                    </Button>
                  )
                }
                fillHeight
                className={
                  selectedCustomer
                    ? "min-w-0 lg:self-stretch lg:contain-size"
                    : "min-w-0"
                }
              >
                <div className="flex shrink-0 flex-wrap justify-between gap-2">
                  <form
                    className="grid min-w-0 flex-auto grid-cols-[minmax(0,1fr)_auto] gap-2"
                    onSubmit={(event) => {
                      event.preventDefault();
                      setQuery(search.trim());
                      setPage(1);
                      if (routeId) void navigate("/customers");
                    }}
                  >
                    <div className="relative">
                      <Input
                        className="ps-10!"
                        aria-label={t("search")}
                        placeholder={t("search")}
                        maxLength={200}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                      />
                      <SearchIcon
                        aria-hidden="true"
                        className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 fill-gray-500 dark:fill-gray-400"
                      />
                    </div>
                    <Button size="sm" type="submit" variant="outline">
                      {t("searchAction")}
                    </Button>
                  </form>
                </div>
                <ul
                  key={`${followUp ?? "all"}:${query}:${page}`}
                  aria-label={t("list")}
                  aria-busy={list === undefined}
                  className="min-h-0 flex-1 divide-y divide-gray-200 overflow-y-auto dark:divide-gray-700"
                >
                  {list?.data.map((customer) => (
                    <li key={customer.id}>
                      <Link
                        to={"/customers/" + customer.id}
                        aria-current={
                          customerId === customer.id ? "page" : undefined
                        }
                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border-s-3 border-transparent px-2 py-2.5 text-sm hover:bg-gray-50 aria-[current=page]:border-kps-primary aria-[current=page]:bg-kps-primary/10 dark:hover:bg-gray-800"
                      >
                        <span className="min-w-0">
                          <span className="block font-semibold break-words text-gray-900 dark:text-gray-100">
                            {customer.name}
                          </span>
                          <span className="text-xs text-gray-500 dark:text-gray-400">
                            {customer.code}
                            {customer.channel &&
                              " · " +
                                t("channels." + customer.channel, {
                                  defaultValue: customer.channel,
                                })}
                          </span>
                          {followUp && customer.next_follow_up && (
                            <span className="mt-1 block text-xs font-medium break-words text-kps-primary dark:text-brand-200">
                              <time dateTime={customer.next_follow_up.due_on}>
                                {formatDateOnly(customer.next_follow_up.due_on)}
                              </time>
                              {" · "}
                              {customer.next_follow_up.title}
                            </span>
                          )}
                        </span>
                        <span className="text-gray-700 dark:text-gray-300">
                          {customer.owner_name || t("unassigned")}
                        </span>
                      </Link>
                    </li>
                  ))}
                  {list?.data.length === 0 && (
                    <li className="text-sm text-gray-600 dark:text-gray-400">
                      {t(
                        followUp && !query
                          ? "reminders.empty." + followUp
                          : "emptyCustomers",
                      )}
                    </li>
                  )}
                  {list === undefined && (
                    <li className="text-sm text-gray-600 dark:text-gray-400">
                      {t("loading")}
                    </li>
                  )}
                </ul>
                {list && list.last_page > 1 && (
                  <div className="flex shrink-0 items-center justify-between gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={page <= 1}
                      onClick={() => setPage(page - 1)}
                    >
                      {t("previous")}
                    </Button>
                    <span>
                      {list.current_page} / {list.last_page}
                    </span>
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={page >= list.last_page}
                      onClick={() => setPage(page + 1)}
                    >
                      {t("next")}
                    </Button>
                  </div>
                )}
              </ComponentCard>
            )}
            {selectedCustomer && (
              <CrmCustomerDetails customer={selectedCustomer} open={open} />
            )}
            {customerId !== null && !selectedCustomer && (
              <p className="text-sm text-gray-600 dark:text-gray-400">
                {detailError || t("loading")}
              </p>
            )}
          </div>
        )}
      </div>
      {dialog.isOpen && capabilities && (
        <CrmForm
          action={mode.action}
          leads={onLeadCompleted ? mode.customer?.website_leads : undefined}
          opportunity={mode.opportunity}
          today={capabilities.business_date}
          onClose={dialog.closeModal}
          onSave={save}
        />
      )}
    </>
  );
}
