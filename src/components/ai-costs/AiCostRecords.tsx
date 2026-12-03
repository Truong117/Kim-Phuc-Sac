import { useTranslation } from "react-i18next";
import ComponentCard from "@/components/common/ComponentCard";
import Button from "@/components/ui/button/Button";
import {
  Table,
  TableBody,
  TableCell,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import type { AiCostData } from "@/types/aiCosts";
import { aiCostMoney, aiCostNumber } from "@/utils/aiCosts";
import { useAiCostFeatureLabel } from "@/hooks/useAiCosts";

export default function AiCostRecords({
  data,
  onPage,
}: {
  data: AiCostData;
  onPage: (page: number) => void;
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiCosts" });
  const featureLabel = useAiCostFeatureLabel();
  const { page, last_page: lastPage } = data.pagination;
  const date = (value: string) =>
    new Intl.DateTimeFormat("vi-VN", {
      timeZone: data.period.timezone,
      dateStyle: "short",
      timeStyle: "short",
    }).format(new Date(value));
  return (
    <ComponentCard title={t("recent")} desc={t("tableHelp")}>
      <div className="max-w-full overflow-x-auto">
        <Table className="text-sm text-gray-700 dark:text-gray-300">
          <TableHeader>
            <TableRow>
              {[
                "started",
                "feature",
                "model",
                "status",
                "attempts",
                "input",
                "output",
                "estimated",
                "reserved",
              ].map((key) => (
                <TableCell
                  key={key}
                  isHeader
                  className="border-b border-gray-200 px-3 py-3 text-start whitespace-nowrap dark:border-gray-800"
                >
                  {t(`columns.${key}`, { defaultValue: t(key) })}
                </TableCell>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {data.records.map((row) => (
              <TableRow key={row.id}>
                <TableCell className="px-3 py-3 whitespace-nowrap">
                  {date(row.started_at)}
                  <span className="block text-xs text-gray-500 dark:text-gray-400">
                    #{row.id}
                  </span>
                </TableCell>
                <TableCell className="px-3 py-3">
                  {featureLabel(row.feature)}
                </TableCell>
                <TableCell className="px-3 py-3 whitespace-nowrap">
                  {row.model}
                </TableCell>
                <TableCell className="px-3 py-3">
                  {t(`statuses.${row.status}`, { defaultValue: row.status })}
                  {row.error_code && (
                    <span className="block text-xs whitespace-nowrap text-error-600 dark:text-error-400">
                      {row.error_code}
                    </span>
                  )}
                </TableCell>
                <TableCell className="px-3 py-3">
                  {aiCostNumber(row.attempts)}
                </TableCell>
                {[row.input_tokens, row.output_tokens].map((value, index) => (
                  <TableCell key={index} className="px-3 py-3">
                    {value === null ? t("unknown") : aiCostNumber(value)}
                  </TableCell>
                ))}
                <TableCell className="px-3 py-3 whitespace-nowrap">
                  {aiCostMoney(row.estimated_cost_microusd)}
                </TableCell>
                <TableCell className="px-3 py-3 whitespace-nowrap">
                  {aiCostMoney(row.reserved_cost_microusd)}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-gray-500 dark:text-gray-400">
          {t("page", { page, total: lastPage })}
        </p>
        <div className="flex gap-2">
          <Button
            size="sm"
            variant="outline"
            disabled={page <= 1}
            onClick={() => onPage(page - 1)}
          >
            {t("previous")}
          </Button>
          <Button
            size="sm"
            variant="outline"
            disabled={page >= lastPage}
            onClick={() => onPage(page + 1)}
          >
            {t("next")}
          </Button>
        </div>
      </div>
    </ComponentCard>
  );
}
