<?php

namespace App\Services\AI;

/** A declared sales total followed by parenthesized customer/product detail. */
final class ReportedRetailSale
{
    public static function item(array $report, array $item): ?array
    {
        $text = trim((string) ($item['result'] ?? ''));
        if (preg_match_all('/doanh\s*(?:thu|số)/iu', $text) !== 1
            || ! preg_match('/^(?:tổng\s+)?doanh\s*(?:thu|số)\s*[:=]?\s*('.ReportedSalesExtractor::NUMBER.')\s*('.ReportedSalesExtractor::MONEY.')?\s*(?=\()/iu', $text, $head)) {
            return null;
        }
        $unit = $head[2] ?? 'đồng';
        $amount = ReportedSalesNumber::parse($head[1], ReportedSalesExtractor::moneyScale($unit));
        $base = ['employee_id' => (int) $report['employee_id'], 'date' => $report['date'],
            'report_id' => (int) $report['report_id'], 'item_id' => (int) $item['item_id'],
            'quote' => mb_substr($text, 0, 220), 'order' => ReportedSalesExtractor::order((string) ($item['content'] ?? ''))];
        // Product detail cannot invalidate an explicitly stated revenue amount.
        $reason = ReportedSalesExtractor::reason(($item['content'] ?? '').' '.$head[0], $report['date']);
        if (preg_match('/hoàn (?:tiền|trả)|trả hàng|hủy(?!\pL)/iu', $text)) {
            $reason = 'scope';
        }
        $facts = [[...$base, 'metric' => 'revenue', 'unit' => 'VND', 'value' => $amount, 'kind' => 'day',
            'reason' => $reason ?? ($amount === null ? 'number' : null)]];
        preg_match_all('/\(([^()]*)\)/us', substr($text, strlen($head[0])), $groups);
        $quantities = [];
        $unknown = $groups[1] === [];
        foreach ($groups[1] as $group) {
            // Customer amounts are a breakdown of the declared total, not extra revenue.
            $products = preg_replace('/^\s*khách(?: hàng)?\s+[\pL\pN._-]+\s*:\s*'.ReportedSalesExtractor::NUMBER.'\s*(?:'.ReportedSalesExtractor::MONEY.')?\s*[.,:]?\s*/iu', '', $group);
            $products = preg_split('/(?:và\s+)?(?:tặng|quà\s*tặng|biếu)(?!\pL)/iu', $products, 2)[0];
            foreach (preg_split('/[,;]|\s+và\s+/iu', $products) as $product) {
                $product = trim($product, " \t\n\r\0\x0B.,:");
                if ($product === '') {
                    continue;
                }
                if (! preg_match('/^(\d+(?:[.,]\d+)*)\s+([\pL][\pL\pN\s._-]*)$/u', $product, $match)) {
                    // Names/codes such as kem đêm or B5 never imply a quantity of one.
                    $unknown = true;

                    continue;
                }
                $quantity = ReportedSalesNumber::parse($match[1], 1000000);
                $unit = preg_match('/^(chai|lọ|hộp|thùng|bộ|combo|gói|cái|chiếc|túi|vỉ|tuýp|lốc|miếng|kg|lít)(?:\s|$)/iu', $match[2], $pack)
                    ? mb_strtolower($pack[1]) : 'sản phẩm';
                if ($quantity === null || ($quantities[$unit] ?? 0) > ReportedSalesNumber::LIMIT - $quantity) {
                    $unknown = true;

                    continue;
                }
                $quantities[$unit] = ($quantities[$unit] ?? 0) + $quantity;
            }
        }
        if ($unknown) {
            $facts[] = [...$base, 'metric' => 'quantity', 'unit' => 'sản phẩm', 'value' => null,
                'kind' => 'entry', 'reason' => 'product_quantity'];
        } else {
            foreach ($quantities as $unit => $quantity) {
                $facts[] = [...$base, 'metric' => 'quantity', 'unit' => $unit, 'value' => $quantity,
                    'kind' => 'entry', 'reason' => $reason];
            }
        }

        return $facts;
    }
}
