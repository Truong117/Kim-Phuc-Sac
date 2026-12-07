<?php

namespace App\Services\AI;

/** Facts are read from source text, never from an AI-generated claim or total. */
final class ReportedSalesExtractor
{
    public const NUMBER = '[-−]?\d+(?:[.,]\d+)*';

    public const MONEY = '(?:triệu|tr|nghìn|ngàn|k|tỷ|tỉ)(?:\s*(?:đồng|vnđ|vnd|đ|₫))?|đồng|vnđ|vnd|₫|đ';

    private const PRODUCT = 'sản\s*phẩm|sp|chai|lọ|hộp|thùng|bộ|combo|gói|cái|chiếc|túi|vỉ|tuýp|lốc|kg|lít';

    public static function item(array $report, array $item): array
    {
        $title = preg_replace('/^\s*[-•–]+\s*/u', '', (string) ($item['content'] ?? ''));
        $retail = ReportedRetailSale::item($report, $item);
        $facts = $retail ?? [];
        $revenueSeen = false;
        $quantitySeen = false;
        foreach (['content', 'result', 'note'] as $field) {
            if ($field === 'result' && $retail !== null) {
                continue;
            }
            $text = (string) ($item[$field] ?? '');
            foreach (preg_split('/[;\n]+|(?<=[.!?])\s+(?=\pL)|,\s+(?=\pL)|\s+và\s+(?=(?:doanh|lũy|luỹ|chi phí|đã bán|bán))/iu', $text) as $clause) {
                $clause = trim($clause);
                $context = $field === 'content' ? $clause : $title.' '.$clause;
                if ($clause === '' || preg_match('/mục tiêu|chỉ tiêu|dự kiến|kế hoạch|ước tính|dự báo/iu', $context)) {
                    continue;
                }
                $revenue = preg_match('/doanh\s*(?:thu|số)/iu', $context) === 1;
                $sale = preg_match('/(?:đã\s+)?bán\s+(?:(?:được|ra|thêm)\s*)?[-−]?\d|đã bán|bán được|bán ra|tiêu thụ|(?:số\s*lượng|\bsl\b).*bán/iu', $clause) === 1
                    || preg_match('/^(?:bán hàng|chốt đơn(?: hàng)?|kết quả bán hàng|số lượng (?:sản phẩm )?(?:đã )?bán)\s*[:.]?$/iu', trim($title)) === 1;
                if (preg_match('/chi phí|công nợ|thu hồi nợ|thu hộ|giá vốn|lợi nhuận|chiết khấu|đơn giá|giá bán|giá\s*[:=]?\s*\d|phí ship/iu', $clause)
                    && ! preg_match('/doanh\s*(?:thu|số)/iu', $clause)) {
                    $revenue = false;
                }
                if (preg_match('/tồn kho|hàng tồn|số tồn|còn lại|nhập kho|nhập hàng|hàng mẫu|dùng thử|tặng/iu', $clause)
                    && ! preg_match('/đã bán|bán được|bán ra|bán\s+\d|tiêu thụ/iu', $clause)) {
                    $sale = false;
                }
                $revenueSeen = $revenueSeen || $revenue;
                $quantitySeen = $quantitySeen || ($sale && preg_match('/số\s*lượng|\bsl\b|'.self::PRODUCT.'/iu', $context));
                $reason = self::reason($context, $report['date']);
                $order = self::order($context);
                $base = ['employee_id' => (int) $report['employee_id'], 'date' => $report['date'],
                    'report_id' => (int) $report['report_id'], 'item_id' => (int) $item['item_id'],
                    'quote' => mb_substr($clause, 0, 220), 'order' => $order, 'reason' => $reason];
                if ($revenue) {
                    // Currency only after a revenue label, not a price/fee in the same line.
                    $tail = preg_match('/doanh\s*(?:thu|số)/iu', $clause)
                        ? preg_split('/doanh\s*(?:thu|số)/iu', $clause, 2)[1] : $clause;
                    $tail = preg_split('/chi phí|công nợ|giá vốn|lợi nhuận|chiết khấu|đơn giá|giá bán|giá\s*[:=]?\s*\d|phí ship/iu', $tail, 2)[0];
                    preg_match_all('/(?<![\pL\pN.,])('.self::NUMBER.')\s*('.self::MONEY.')(?![\pL\pN])/iu', $tail, $money, PREG_SET_ORDER);
                    if (! $money && preg_match('/^\s*[:=]?\s*(?:(?:hôm nay|trong ngày|ngày)\s+)?(?:(?:đạt|là)\s+)?('.self::NUMBER.')\s*[.!]?$/iu', $tail, $bare)) {
                        if ($bare[1] === '0' || preg_match('/^\d{4,}$|^\d{1,3}(?:[.,]\d{3})+$/D', $bare[1])) {
                            $money = [[null, $bare[1], 'đồng']];
                        }
                    }
                    if (! $money && preg_match('/(?:không|chưa) (?:có|phát sinh) doanh\s*(?:thu|số)/iu', $clause)) {
                        $money = [[null, '0', 'đồng']];
                    }
                    if (preg_match('/\d\s*(?:USD|EUR|\$|€)|(?:USD|EUR|\$|€)\s*\d/iu', $tail)) {
                        $facts[] = [...$base, 'metric' => 'revenue', 'unit' => 'VND', 'value' => null, 'kind' => 'unscoped', 'reason' => 'currency'];
                    } elseif ($money) {
                        $values = [];
                        foreach ($money as $m) {
                            $values[] = ReportedSalesNumber::parse($m[1], self::moneyScale($m[2]));
                        }
                        $value = count($values) === 1 ? $values[0] : null;
                        $facts[] = [...$base, 'metric' => 'revenue', 'unit' => 'VND', 'value' => $value,
                            'kind' => $order || preg_match('/(?:theo|từ|của|cho) (?:đơn|giao dịch)/iu', $context) ? 'entry'
                                : (preg_match('/hôm nay|trong ngày|doanh\s*(?:thu|số) ngày/iu', $context) ? 'day' : 'unscoped'),
                            'reason' => $reason ?? ($value === null ? 'number' : null)];
                    }
                    if (! $money && $field !== 'content'
                        && preg_match('/doanh\s*(?:thu|số)/iu', $clause)
                        && ! preg_match('/^doanh\s*(?:thu|số)\s*[:=]?$/iu', $clause)) {
                        $facts[] = [...$base, 'metric' => 'revenue', 'unit' => 'VND', 'value' => null,
                            'kind' => 'unscoped', 'reason' => $reason ?? 'number'];
                    }
                }
                if ($sale) {
                    preg_match_all('/(?<![\pL\pN.,])('.self::NUMBER.')\s*('.self::PRODUCT.')(?![\pL\pN])/iu', $clause, $quantities, PREG_SET_ORDER);
                    if (! $quantities && preg_match('/(?:không|chưa) bán (?:được )?(?:sản phẩm|sp)|không phát sinh bán hàng/iu', $clause)) {
                        $quantities = [[null, '0', 'sản phẩm']];
                    }
                    if (! $quantities && preg_match('/(?:số\s*lượng|đã bán|bán được|bán ra).*?(?:chưa rõ|chưa chốt|chưa xác định|chưa thống kê)/iu', $clause)) {
                        $facts[] = [...$base, 'metric' => 'quantity', 'unit' => 'sản phẩm', 'value' => null,
                            'kind' => 'unscoped', 'reason' => $reason ?? 'number'];
                    }
                    foreach ($quantities as $q) {
                        $unit = mb_strtolower(preg_replace('/\s+/u', ' ', trim($q[2])));
                        $unit = in_array($unit, ['sp', 'sản phẩm'], true) ? 'sản phẩm' : $unit;
                        $value = ReportedSalesNumber::parse($q[1], 1000000);
                        $facts[] = [...$base, 'metric' => 'quantity', 'unit' => $unit, 'value' => $value,
                            'kind' => preg_match('/tổng(?: số lượng| số sản phẩm)? (?:đã )?bán|tổng số lượng.*bán/iu', $context) ? 'day' : 'entry',
                            'reason' => $reason ?? (count(array_filter($quantities, fn ($other) => mb_strtolower($other[2]) === mb_strtolower($q[2]))) > 1 ? 'conflicting_totals' : ($value === null ? 'number' : null))];
                    }
                }
            }
        }
        foreach (['revenue' => $revenueSeen, 'quantity' => $quantitySeen] as $metric => $seen) {
            if ($seen && ! in_array($metric, array_column($facts, 'metric'), true)) {
                $facts[] = ['employee_id' => (int) $report['employee_id'], 'date' => $report['date'],
                    'report_id' => (int) $report['report_id'], 'item_id' => (int) $item['item_id'],
                    'quote' => mb_substr(trim($title.' '.($item['result'] ?? '')), 0, 220), 'order' => null,
                    'metric' => $metric, 'unit' => $metric === 'revenue' ? 'VND' : 'sản phẩm',
                    'value' => null, 'kind' => 'unscoped', 'reason' => 'number'];
            }
        }
        $retailValues = [];
        foreach ($retail ?? [] as $fact) {
            if ($fact['reason'] === null && $fact['value'] !== null) {
                $key = json_encode([$fact['metric'], $fact['unit'], $fact['order']]);
                $retailValues[$key][$fact['value']] = true;
            }
        }
        $unique = [];
        foreach ($facts as $fact) {
            if ($retail !== null && ! array_key_exists('retail_signature', $fact) && $fact['reason'] === null && $fact['value'] !== null) {
                $key = json_encode([$fact['metric'], $fact['unit'], $fact['order']]);
                if (isset($retailValues[$key][$fact['value']])) {
                    // The declared retail result repeated in title/note is still one sale.
                    continue;
                }
                if (isset($retailValues[$key]) && $fact['kind'] !== 'day') {
                    // A different unscoped value in the same item is not a day total.
                    $fact['reason'] = 'conflicting_totals';
                }
            }
            // The same fact repeated in content/result/note is one source fact.
            $key = json_encode(array_intersect_key($fact, array_flip(['metric', 'unit', 'value', 'kind', 'order', 'reason', 'quote'])));
            $unique[$key] ??= $fact;
        }

        return array_values($unique);
    }

    public static function reason(string $text, string $date): ?string
    {
        if (preg_match('/lũy kế|luỹ kế|cộng dồn|tính đến|từ đầu (?:tháng|năm|tuần)|nhắc lại|đã báo cáo|tháng trước|tuần trước|hôm qua|(?:cả |trong )?(?:tuần|tháng|năm)/iu', $text)) {
            return 'cumulative';
        }
        if (preg_match('/hoàn (?:tiền|trả)|trả hàng|(?<!\pL)hủy(?!\pL)|âm\s*\d|(?:tăng|giảm|bình quân|trung bình|nâng)\s*doanh\s*(?:thu|số)|doanh\s*(?:thu|số)\s*(?:tăng|giảm|bình quân|trung bình)|so với|toàn công ty|cả nhóm|doanh\s*(?:thu|số) (?:nhóm|team|phòng|công ty)/iu', $text)) {
            return 'scope';
        }
        if (preg_match('/doanh\s*(?:thu|số)\s*[:=]?\s*\(\s*\d+(?:[.,]\d+)*|\d+(?:[.,]\d+)*\s*(?:đến|tới)\s*\d|khoảng|xấp xỉ|ít nhất|hơn|gần|[<>≈]/iu', $text)) {
            return 'number';
        }
        preg_match_all('~(?<![\d/])(\d{1,2})/(\d{1,2})(?:/(\d{4}))?(?![\d/])~u', $text, $dates, PREG_SET_ORDER);
        foreach ($dates as $reference) {
            if (checkdate((int) $reference[2], (int) $reference[1], (int) ($reference[3] ?? substr($date, 0, 4)))
                && (sprintf('%02d-%02d', $reference[2], $reference[1]) !== substr($date, 5)
                    || (isset($reference[3]) && $reference[3] !== substr($date, 0, 4)))) {
                return 'date';
            }
        }

        return null;
    }

    public static function order(string $text): ?string
    {
        if (! preg_match('/(?:mã\s*đơn|đơn(?: hàng)?|order)\s*[:#-]?\s*([\pL\pN][\pL\pN._\/-]{0,49})/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $id = $m[1][0];
        $tail = mb_substr($text, mb_strlen(substr($text, 0, $m[1][1])) + mb_strlen($id));
        if (preg_match('/^\d+(?:'.self::PRODUCT.'|'.self::MONEY.')$/iu', $id)
            || (! preg_match('/\d/u', $id) && $id !== mb_strtoupper($id))
            || preg_match('/^\s*(?:'.self::PRODUCT.'|triệu|tr|đồng|đơn)(?!\pL)/iu', $tail)) {
            return null;
        }

        return mb_strtoupper($id);
    }

    public static function moneyScale(string $unit): int
    {
        return match (true) {
            preg_match('/^(?:triệu|tr)(?!\pL)/iu', $unit) === 1 => 1000000,
            preg_match('/^(?:nghìn|ngàn|k)(?!\pL)/iu', $unit) === 1 => 1000,
            preg_match('/^(?:tỷ|tỉ)(?!\pL)/iu', $unit) === 1 => 1000000000,
            default => 1,
        };
    }
}
