<?php

namespace App\Services\AI;

/** A declared sales total followed by parenthesized customer/product detail. */
final class ReportedRetailSale
{
    public static function item(array $report, array $item): ?array
    {
        $text = trim((string) ($item['result'] ?? ''));
        if (preg_match_all('/doanh\s*(?:thu|số)/iu', $text) !== 1
            || ! preg_match('/^(?:tổng\s+)?doanh\s*(?:thu|số)\s*(?:(?:hôm nay|trong ngày)\s*)?[:=]?\s*('.ReportedSalesExtractor::NUMBER.')\s*('.ReportedSalesExtractor::MONEY.')?\s*(?=\()/iu', $text, $head)) {
            return null;
        }
        $unit = $head[2] ?? 'đồng';
        $amount = ReportedSalesNumber::parse($head[1], ReportedSalesExtractor::moneyScale($unit));
        $base = ['employee_id' => (int) $report['employee_id'], 'date' => $report['date'],
            'report_id' => (int) $report['report_id'], 'item_id' => (int) $item['item_id'],
            'quote' => mb_substr($text, 0, 220), 'order' => ReportedSalesExtractor::order((string) ($item['content'] ?? ''))];
        // Product detail cannot invalidate an explicitly stated revenue amount.
        $reason = ReportedSalesExtractor::reason(($item['content'] ?? '').' '.$head[0], $report['date']);
        if (preg_match('/lũy kế|luỹ kế|cộng dồn|tính đến|từ đầu (?:tháng|năm|tuần)|nhắc lại|đã báo cáo|tháng trước|tuần trước|hôm qua/iu', $text)) {
            $reason ??= 'cumulative';
        }
        if (preg_match('/hoàn (?:tiền|trả)|trả hàng|hủy(?!\pL)/iu', $text)) {
            $reason = 'scope';
        }
        // A product/customer breakdown belongs to this work item, not automatically
        // to the whole day. Only an explicit daily total supersedes transaction lines.
        $kind = $base['order'] === null && preg_match('/tổng\s+doanh\s*(?:thu|số)|doanh\s*(?:thu|số)\s+(?:(?:của|cả)\s+)?(?:(?:hôm nay|trong ngày)(?!\pL)|ngày(?:\s|[:=]|$))/iu', ($item['content'] ?? '').' '.$head[0]) ? 'day' : 'entry';
        $base['retail_signature'] = $kind === 'entry' && $base['order'] === null
            ? hash('sha256', json_encode([$amount, mb_strtolower(preg_replace('/\s+/u', '', substr($text, strlen($head[0]))))])) : null;
        $facts = [[...$base, 'metric' => 'revenue', 'unit' => 'VND', 'value' => $amount, 'kind' => $kind,
            'reason' => $reason ?? ($amount === null ? 'number' : null)]];
        $detail = self::parentheses(substr($text, strlen($head[0])));
        $quantities = [];
        $unknown = $detail === null || $detail['groups'] === [] || trim($detail['outside'], " \t\n\r.,;") !== '';
        foreach ($detail['groups'] ?? [] as $outer) {
            $group = $outer['text'];
            if (preg_match('/(?:trong đó|bao gồm|gồm|kể cả)[^;]*(?:tặng|biếu)/iu', $group)) {
                $unknown = true;
            }
            // Remove only a nested gift note, retaining paid products on either side.
            // A flat regex sees only the innermost parentheses and loses the sale list.
            $nested = self::parentheses($group);
            foreach (array_reverse($nested['groups'] ?? []) as $part) {
                if (preg_match('/^\s*(?:tặng|quà\s*tặng|biếu)(?!\pL)/iu', $part['text'])) {
                    $group = substr_replace($group, ' ', $part['start'], $part['length']);
                }
            }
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
        if ($unknown || $quantities === []) {
            $facts[] = [...$base, 'metric' => 'quantity', 'unit' => 'sản phẩm', 'value' => null,
                'kind' => 'entry', 'reason' => 'product_quantity'];
        } else {
            foreach ($quantities as $unit => $quantity) {
                $facts[] = [...$base, 'metric' => 'quantity', 'unit' => $unit, 'value' => $quantity,
                    'kind' => $kind, 'reason' => $reason];
            }
        }

        return $facts;
    }

    /** @return array{groups: list<array{text: string, start: int, length: int}>, outside: string}|null */
    private static function parentheses(string $text): ?array
    {
        $groups = [];
        $outside = '';
        $depth = 0;
        $start = $end = 0;
        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            if ($text[$i] === '(') {
                if ($depth === 0) {
                    $outside .= substr($text, $end, $i - $end);
                    $start = $i;
                }
                $depth++;
            } elseif ($text[$i] === ')') {
                if ($depth === 0) {
                    return null;
                }
                $depth--;
                if ($depth === 0) {
                    $groups[] = ['text' => substr($text, $start + 1, $i - $start - 1), 'start' => $start, 'length' => $i - $start + 1];
                    $end = $i + 1;
                }
            }
        }

        return $depth !== 0 ? null : ['groups' => $groups, 'outside' => $outside.substr($text, $end)];
    }
}
