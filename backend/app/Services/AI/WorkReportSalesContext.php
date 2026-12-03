<?php

namespace App\Services\AI;

/** Small, server-calculated facts from the same frozen sources as the reader/Word export. */
final class WorkReportSalesContext
{
    public static function fields(array $snapshot, array $settings, ?int $employeeId = null): array
    {
        if (! WorkReportAnalysisOutput::isFocused($settings)) {
            return [];
        }
        $reports = $employeeId === null ? $snapshot['reports'] : array_values(array_filter(
            $snapshot['reports'], fn ($report) => (int) $report['employee_id'] === $employeeId,
        ));
        $sales = ReportedSalesTotals::calculate($reports, $snapshot['period'])['total'];
        foreach (['revenue', 'quantity'] as $key) {
            $reasons = array_count_values(array_column($sales[$key]['issues'], 'reason'));
            unset($sales[$key]['issues']);
            $sales[$key]['review_reasons'] = $reasons;
        }

        return ['report_style' => 'focused-v1',
            'sales_scope' => ['kind' => $employeeId === null ? 'company_period' : 'employee_period',
                'employee_id' => $employeeId, 'independent_of_ai_coverage' => true],
            'sales_metrics' => $sales];
    }

    public static function employees(array $snapshot, array $settings): array
    {
        $contexts = [];
        if (WorkReportAnalysisOutput::isFocused($settings)) {
            foreach (array_unique(array_column($snapshot['reports'], 'employee_id')) as $id) {
                $contexts[$id] = self::fields($snapshot, $settings, (int) $id);
            }
        }

        return $contexts;
    }
}
