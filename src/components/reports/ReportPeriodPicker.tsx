import { useId, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import KpsDatePicker from "@/components/common/KpsDatePicker";
import Button from "@/components/ui/button/Button";
import Select from "@/components/form/Select";
import { ArrowRightIcon, CalenderIcon } from "@/icons";
import { useClickOutside } from "@/hooks/useClickOutside";
import {
  addDaysToDateOnly,
  dateOnlyFromParts,
  formatDateOnly,
  monthFromDateOnly,
  monthIndex,
  shiftCalendarMonth,
  type CalendarMonth,
} from "@/utils/dateOnly";
import {
  previousReportMonth,
  reportRangeDays,
  reportWeek,
  type ReportMode,
  type ReportRange,
} from "@/utils/reportPeriod";

interface Props {
  mode: ReportMode;
  value: ReportRange;
  onChange: (value: ReportRange) => void;
  minDate: string;
  maxDate: string;
  disabled?: boolean;
}

export default function ReportPeriodPicker({
  mode,
  value,
  onChange,
  minDate,
  maxDate,
  disabled,
}: Props) {
  const { t } = useTranslation("common", { keyPrefix: "reportPeriod" });
  const id = useId();
  const container = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const [open, setOpen] = useState(false);
  const [draft, setDraft] = useState<{ start: string; end: string | null }>(
    value,
  );
  const [anchor, setAnchor] = useState<string | null>(null);
  const [hover, setHover] = useState<string | null>(null);
  const [visible, setVisible] = useState(() => monthFromDateOnly(value.start));
  const [focused, setFocused] = useState(value.start);
  const close = () => {
    setOpen(false);
    setHover(null);
  };
  useClickOutside(container, close);
  const selectable = (date: string) => date >= minDate && date <= maxDate;
  const focusDate = (date: string) => {
    setFocused(date);
    window.requestAnimationFrame(() =>
      container.current
        ?.querySelector<HTMLButtonElement>(`[data-range-date="${date}"]`)
        ?.focus(),
    );
  };
  const setRange = (range: ReportRange) => {
    setDraft(range);
    setAnchor(null);
    setHover(null);
    setVisible(monthFromDateOnly(range.start));
    setFocused(range.start);
  };
  const restoreFocus = () =>
    window.requestAnimationFrame(() => trigger.current?.focus());

  if (mode !== "month")
    return (
      <KpsDatePicker
        id="report-period-end"
        value={value.end}
        onChange={(end) =>
          onChange(
            mode === "day"
              ? { start: end, end }
              : end === value.end
                ? value
                : reportWeek(end),
          )
        }
        ariaLabel={t(mode === "day" ? "dayLabel" : "weekLabel")}
        placeholder={t("choose")}
        minDate={minDate}
        maxDate={maxDate}
        disabled={disabled}
        isDateDisabled={(day) =>
          mode === "week" &&
          day !== value.end &&
          (reportWeek(day).start < minDate || reportWeek(day).end > maxDate)
        }
        hint={
          mode === "week"
            ? `${formatDateOnly(value.start)} – ${formatDateOnly(value.end)}`
            : undefined
        }
      />
    );

  const selected =
    draft.start && draft.end ? { start: draft.start, end: draft.end } : null;
  const days = selected ? reportRangeDays(selected) : 0;
  const invalid =
    selected &&
    (days < 1 ||
      days > 31 ||
      !selectable(selected.start) ||
      !selectable(selected.end));
  const preview =
    anchor && hover
      ? {
          start: anchor < hover ? anchor : hover,
          end: anchor > hover ? anchor : hover,
        }
      : { start: draft.start, end: draft.end ?? draft.start };
  const firstMonth = monthFromDateOnly(minDate);
  const lastMonth = monthFromDateOnly(maxDate);
  const showMonth = (target: CalendarMonth) => {
    const bounded =
      monthIndex(target) < monthIndex(firstMonth)
        ? firstMonth
        : monthIndex(target) > monthIndex(lastMonth)
          ? lastMonth
          : target;
    setVisible(bounded);
    const firstDate = dateOnlyFromParts(bounded.year, bounded.month, 1);
    setFocused(firstDate < minDate ? minDate : firstDate);
    setHover(null);
  };
  const monthOptions = Array.from({ length: 12 }, (_, month) => ({
    year: visible.year,
    month,
  }))
    .filter(
      (month) =>
        monthIndex(month) >= monthIndex(firstMonth) &&
        monthIndex(month) <= monthIndex(lastMonth),
    )
    .map(({ month }) => ({
      value: String(month),
      label: t("monthOption", { month: month + 1 }),
    }));
  const yearOptions = Array.from(
    { length: lastMonth.year - firstMonth.year + 1 },
    (_, offset) => {
      const year = String(firstMonth.year + offset);
      return { value: year, label: year };
    },
  );
  const weekdays = Array.from({ length: 7 }, (_, index) =>
    new Intl.DateTimeFormat("vi-VN", {
      weekday: "short",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2026, 0, 5 + index))),
  );

  const calendar = () => {
    const month = visible;
    const first = new Date(Date.UTC(month.year, month.month, 1));
    const blanks = (first.getUTCDay() + 6) % 7;
    const length = new Date(
      Date.UTC(month.year, month.month + 1, 0),
    ).getUTCDate();
    return (
      <section
        className="min-w-0"
        aria-label={t("calendarMonth", {
          month: month.month + 1,
          year: month.year,
        })}
      >
        <h3 className="sr-only" aria-live="polite">
          {t("calendarMonth", { month: month.month + 1, year: month.year })}
        </h3>
        <div className="grid grid-cols-7 text-center text-theme-xs text-gray-500 dark:text-gray-400">
          {weekdays.map((day) => (
            <span key={day} className="pb-2">
              {day}
            </span>
          ))}
        </div>
        <div className="grid grid-cols-7 gap-y-1">
          {Array.from({ length: 42 }, (_, i) => {
            const day = i - blanks + 1;
            if (day < 1 || day > length)
              return <span key={i} aria-hidden="true" className="min-h-10" />;
            const date = dateOnlyFromParts(month.year, month.month, day);
            const inRange = Boolean(
              preview.start && date >= preview.start && date <= preview.end,
            );
            const start = date === preview.start,
              end = date === preview.end;
            return (
              <div
                key={date}
                className={`relative flex min-h-10 min-w-0 items-center justify-center ${inRange && !start && !end ? "bg-kps-primary/15 dark:bg-kps-primary/25" : ""}`}
              >
                {inRange && start && !end && (
                  <span
                    aria-hidden="true"
                    className="absolute inset-y-0 end-0 w-1/2 bg-kps-primary/15 dark:bg-kps-primary/25"
                  />
                )}
                {inRange && end && !start && (
                  <span
                    aria-hidden="true"
                    className="absolute inset-y-0 start-0 w-1/2 bg-kps-primary/15 dark:bg-kps-primary/25"
                  />
                )}
                <button
                  type="button"
                  data-range-date={date}
                  disabled={!selectable(date)}
                  tabIndex={date === focused ? 0 : -1}
                  aria-label={`${formatDateOnly(date)}${start ? ` · ${t("start")}` : end ? ` · ${t("end")}` : ""}`}
                  aria-pressed={inRange}
                  className={`relative z-1 flex size-9 max-w-full items-center justify-center rounded-full text-theme-xs focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-kps-primary disabled:opacity-30 ${inRange && (start || end) ? "bg-kps-primary font-medium text-white" : "text-gray-800 hover:bg-kps-primary/10 dark:text-gray-200"}`}
                  onMouseEnter={() => {
                    if (anchor) setHover(date);
                  }}
                  onFocus={() => {
                    setFocused(date);
                    if (anchor) setHover(date);
                  }}
                  onKeyDown={(event) => {
                    const delta = (
                      {
                        ArrowLeft: -1,
                        ArrowRight: 1,
                        ArrowUp: -7,
                        ArrowDown: 7,
                      } as Record<string, number>
                    )[event.key];
                    if (delta !== undefined) {
                      event.preventDefault();
                      const next = addDaysToDateOnly(date, delta);
                      if (selectable(next)) {
                        setVisible(monthFromDateOnly(next));
                        focusDate(next);
                      }
                    }
                  }}
                  onClick={() => {
                    setHover(null);
                    if (anchor) {
                      setDraft({
                        start: anchor < date ? anchor : date,
                        end: anchor > date ? anchor : date,
                      });
                      setAnchor(null);
                    } else {
                      setDraft({ start: date, end: null });
                      setAnchor(date);
                    }
                  }}
                >
                  {day}
                </button>
              </div>
            );
          })}
        </div>
      </section>
    );
  };

  return (
    <div
      ref={container}
      className="relative min-w-0"
      onKeyDown={(event) => {
        if (event.key === "Escape" && open) {
          event.preventDefault();
          close();
          restoreFocus();
        }
      }}
    >
      <button
        ref={trigger}
        type="button"
        id="report-period-end"
        disabled={disabled}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={id}
        aria-label={`${t("rangeLabel")}: ${formatDateOnly(value.start)} – ${formatDateOnly(value.end)}`}
        className="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-start text-sm text-gray-800 focus-visible:outline-2 focus-visible:outline-kps-primary disabled:opacity-50 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
        onClick={() => {
          if (open) close();
          else {
            setRange(value);
            setOpen(true);
            focusDate(value.start);
          }
        }}
      >
        <span>
          {formatDateOnly(value.start)} – {formatDateOnly(value.end)}
        </span>
        <CalenderIcon
          className="size-5 shrink-0 text-kps-primary dark:text-sidebar-selected"
          aria-hidden="true"
        />
      </button>
      {open && (
        <div
          id={id}
          role="dialog"
          aria-label={t("rangeLabel")}
          className="relative z-50 mt-2 w-full rounded-xl border border-gray-200 bg-white p-3 shadow-theme-lg sm:absolute sm:start-0 sm:w-96 sm:max-w-[calc(100vw-2rem)] sm:p-4 dark:border-gray-700 dark:bg-gray-900"
          onMouseLeave={() => setHover(null)}
        >
          <div className="mb-3 flex items-center justify-between">
            <h2 className="text-sm font-medium text-gray-900 dark:text-white">
              {t("rangeLabel")}
            </h2>
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                close();
                restoreFocus();
              }}
            >
              {t("close")}
            </Button>
          </div>
          <div className="mb-3 grid grid-cols-2 gap-3">
            {(["start", "end"] as const).map((part) => (
              <div
                key={part}
                className={`rounded-lg border p-2 ${part === (anchor ? "end" : "start") ? "border-kps-primary bg-kps-primary/5" : "border-gray-200 dark:border-gray-700"}`}
              >
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">
                  {t(part)}
                </p>
                <p className="text-sm text-gray-900 dark:text-white">
                  {draft[part] ? formatDateOnly(draft[part]!) : t("choose")}
                </p>
              </div>
            ))}
          </div>
          <div className="mb-3 flex flex-wrap gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={() => setRange(previousReportMonth(maxDate))}
            >
              {t("lastMonth")}
            </Button>
            <Button
              size="sm"
              variant="outline"
              onClick={() =>
                setRange({ start: maxDate.slice(0, 7) + "-01", end: maxDate })
              }
            >
              {t("thisMonth")}
            </Button>
          </div>
          <div className="mb-3 grid grid-cols-2 gap-2">
            <Select
              aria-label={t("chooseMonth")}
              placeholder={t("chooseMonth")}
              value={String(visible.month)}
              options={monthOptions}
              onChange={(month) =>
                showMonth({ ...visible, month: Number(month) })
              }
            />
            <Select
              aria-label={t("chooseYear")}
              placeholder={t("chooseYear")}
              value={String(visible.year)}
              options={yearOptions}
              onChange={(year) => showMonth({ ...visible, year: Number(year) })}
            />
          </div>
          <div className="mb-3 flex items-center justify-between gap-2">
            <button
              type="button"
              className="flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-kps-primary hover:bg-kps-primary/10 focus-visible:outline-2 focus-visible:outline-kps-primary disabled:cursor-not-allowed disabled:opacity-30 dark:border-gray-700 dark:text-sidebar-selected"
              aria-label={t("previousMonth")}
              disabled={monthIndex(visible) <= monthIndex(firstMonth)}
              onClick={() => showMonth(shiftCalendarMonth(visible, -1))}
            >
              <ArrowRightIcon
                className="size-5 rotate-180 fill-current rtl:rotate-0"
                aria-hidden="true"
              />
            </button>
            <p className="text-center text-theme-xs text-gray-500 dark:text-gray-400">
              {t(anchor ? "chooseEnd" : "chooseStart")}
            </p>
            <button
              type="button"
              className="flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-kps-primary hover:bg-kps-primary/10 focus-visible:outline-2 focus-visible:outline-kps-primary disabled:cursor-not-allowed disabled:opacity-30 dark:border-gray-700 dark:text-sidebar-selected"
              aria-label={t("nextMonth")}
              disabled={monthIndex(visible) >= monthIndex(lastMonth)}
              onClick={() => showMonth(shiftCalendarMonth(visible, 1))}
            >
              <ArrowRightIcon
                className="size-5 fill-current rtl:rotate-180"
                aria-hidden="true"
              />
            </button>
          </div>
          {calendar()}
          <p
            role={invalid ? "alert" : "status"}
            className={`my-3 text-theme-xs ${invalid ? "text-error-600 dark:text-error-300" : "text-gray-500 dark:text-gray-400"}`}
          >
            {invalid
              ? t("invalidRange")
              : selected
                ? t("selected", { days })
                : t("chooseEnd")}
          </p>
          <p className="mb-3 text-theme-xs leading-5 text-gray-500 dark:text-gray-400">
            {t("historyRange", {
              start: formatDateOnly(minDate),
              end: formatDateOnly(maxDate),
            })}
          </p>
          <div className="flex items-center justify-end gap-2 border-t border-gray-200 pt-3 dark:border-gray-700">
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                close();
                restoreFocus();
              }}
            >
              {t("cancel")}
            </Button>
            <Button
              size="sm"
              disabled={!selected || Boolean(invalid)}
              onClick={() => {
                if (selected && !invalid) {
                  onChange(selected);
                  close();
                  restoreFocus();
                }
              }}
            >
              {t("apply")}
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
