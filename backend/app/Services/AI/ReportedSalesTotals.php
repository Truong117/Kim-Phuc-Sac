<?php

namespace App\Services\AI;

/** Read-only calculation over the exact authorized/frozen source period. */
final class ReportedSalesTotals
{
    public static function calculate(array $reports, array $period): array
    {
        $facts = $people = $seen = [];
        foreach ($reports as $report) {
            if ($report['date'] < $period['start_date'] || $report['date'] > $period['end_date']) {
                continue;
            }
            $people[(int) $report['employee_id']][$report['report_id']] = true;
            foreach ($report['items'] as $item) {
                $key = $report['report_id'].':'.$item['item_id'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                array_push($facts, ...ReportedSalesExtractor::item($report, $item));
            }
        }
        $orders = [];
        foreach ($facts as $index => $fact) {
            if ($fact['order'] !== null) {
                $orders[$fact['metric'].'|'.$fact['order']][$fact['report_id'].':'.$fact['item_id']][] = $index;
            }
        }
        foreach ($orders as $sources) {
            if (count($sources) > 1) {
                foreach ($sources as $indices) {
                    foreach ($indices as $index) {
                        $facts[$index]['reason'] = 'duplicate_order';
                    }
                }
            }
        }
        $employees = [];
        foreach ($people as $id => $ids) {
            $employees[$id] = self::summary(array_values(array_filter($facts, fn ($f) => $f['employee_id'] === $id)), count($ids));
        }

        return ['total' => self::summary($facts, array_sum(array_map('count', $people))), 'employees' => $employees];
    }

    private static function summary(array $facts, int $reportCount): array
    {
        return ['version' => 'reported-sales-v1', 'report_count' => $reportCount,
            'revenue' => self::metric($facts, 'revenue'), 'quantity' => self::metric($facts, 'quantity')];
    }

    private static function metric(array $facts, string $metric): array
    {
        $groups = $issues = $sourceReports = [];
        foreach ($facts as $fact) {
            if ($fact['metric'] !== $metric) {
                continue;
            }
            $sourceReports[$fact['report_id']] = true;
            $key = $fact['employee_id'].':'.$fact['date'].':'.$fact['unit'];
            $groups[$key][] = $fact;
        }
        $sums = [];
        foreach ($groups as $rows) {
            $bad = array_filter($rows, fn ($r) => $r['reason'] !== null);
            if ($bad) {
                foreach ($bad as $row) {
                    self::issue($issues, $row, $row['reason']);
                }

                continue;
            }
            $daily = array_filter($rows, fn ($r) => $r['kind'] === 'day');
            $unscoped = array_filter($rows, fn ($r) => $r['kind'] === 'unscoped');
            $entries = array_filter($rows, fn ($r) => $r['kind'] === 'entry');
            $entrySum = 0;
            $entrySources = $retailSources = [];
            $ambiguous = count($unscoped) > 1;
            foreach ($entries as $row) {
                $key = $row['report_id'].':'.$row['item_id'];
                if (isset($entrySources[$key]) && $row['order'] === null) {
                    $ambiguous = true;
                }
                $entrySources[$key] = true;
                $signature = $row['retail_signature'] ?? null;
                if ($signature !== null) {
                    if (isset($retailSources[$signature])) {
                        $ambiguous = true;
                    }
                    $retailSources[$signature] = true;
                }
                if ($entrySum > ReportedSalesNumber::LIMIT - $row['value']) {
                    $ambiguous = true;
                    break;
                }
                $entrySum += $row['value'];
            }
            $totals = array_unique(array_column([...$daily, ...$unscoped], 'value'));
            if (count($totals) > 1 || ($totals && $entrySum > reset($totals))) {
                $ambiguous = true;
            }
            if ($ambiguous) {
                foreach ($rows as $row) {
                    self::issue($issues, $row, 'conflicting_totals');
                }

                continue;
            }
            $value = $totals ? reset($totals) : $entrySum;
            $unit = $rows[0]['unit'];
            if (($sums[$unit] ?? 0) > ReportedSalesNumber::LIMIT - $value) {
                self::issue($issues, $rows[0], 'number');

                continue;
            }
            $sums[$unit] = ($sums[$unit] ?? 0) + $value;
        }
        $nonzero = array_filter($sums, fn ($value) => $value > 0);
        $effective = $nonzero ?: $sums;
        if (count($effective) > 1 && $metric === 'quantity') {
            foreach ($groups as $rows) {
                self::issue($issues, $rows[0], 'mixed_units');
            }
        }
        $unit = count($effective) === 1 ? array_key_first($effective) : ($metric === 'revenue' ? 'VND' : null);
        $scale = $metric === 'revenue' ? 1 : 1000000;
        $status = $issues ? 'needs_confirmation' : ($groups ? 'confirmed' : 'not_reported');
        $value = $status === 'confirmed' && $unit !== null ? ReportedSalesNumber::value($effective[$unit], $scale) : null;

        return ['status' => $status, 'value' => $value, 'unit' => $unit,
            'source_report_count' => count($sourceReports),
            'breakdown' => array_map(fn ($unit, $sum) => ['unit' => $unit, 'value' => ReportedSalesNumber::value($sum, $scale)], array_keys($sums), array_values($sums)),
            'issues' => array_values($issues)];
    }

    private static function issue(array &$issues, array $fact, string $reason): void
    {
        $issues[$fact['report_id'].':'.$fact['item_id'].':'.$reason] = [
            'report_id' => $fact['report_id'], 'item_id' => $fact['item_id'],
            'date' => $fact['date'], 'reason' => $reason, 'quote' => $fact['quote'],
        ];
    }
}
