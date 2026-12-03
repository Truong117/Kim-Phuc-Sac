import { useTranslation } from "react-i18next";
import ComponentCard from "@/components/common/ComponentCard";
import {
  Table,
  TableBody,
  TableCell,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import type { AiCostGroup } from "@/types/aiCosts";
import { formatAiReportDate } from "@/utils/aiReportDate";
import { aiCostMoney, aiCostNumber } from "@/utils/aiCosts";
import { useAiCostFeatureLabel } from "@/hooks/useAiCosts";

export default function AiCostBreakdown({
  title,
  rows,
  kind,
}: {
  title: string;
  rows: AiCostGroup[];
  kind: "day" | "feature" | "model";
}) {
  const { t } = useTranslation("common", { keyPrefix: "aiCosts" });
  const featureLabel = useAiCostFeatureLabel();
  return (
    <ComponentCard title={title} desc={t("tableHelp")}>
      <div className="max-w-full overflow-x-auto">
        <Table className="text-sm text-gray-700 dark:text-gray-300">
          <TableHeader>
            <TableRow>
              {[
                kind,
                "estimated",
                "records",
                "attempts",
                "input",
                "output",
                "errorRecords",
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
            {rows.map((row) => (
              <TableRow key={row.key}>
                <TableCell className="min-w-36 px-3 py-3 whitespace-nowrap">
                  {kind === "day"
                    ? formatAiReportDate(row.key)
                    : kind === "feature"
                      ? featureLabel(row.key)
                      : row.key}
                </TableCell>
                <TableCell className="px-3 py-3 font-semibold whitespace-nowrap">
                  {aiCostMoney(row.estimated_cost_microusd)}
                </TableCell>
                {[
                  row.records,
                  row.attempts,
                  row.input_tokens,
                  row.output_tokens,
                  row.failed + row.rejected,
                ].map((value, index) => (
                  <TableCell key={index} className="px-3 py-3 tabular-nums">
                    {aiCostNumber(value)}
                  </TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
    </ComponentCard>
  );
}
