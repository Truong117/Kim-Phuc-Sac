<?php

namespace App\Services\Reports;

use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

final class WeeklyReportWord
{
    private const BULLET_LIST = 1;

    public function download(array $period, array $employees, ?array $company = null, ?string $context = null): BinaryFileResponse
    {
        $date = fn ($s) => implode('/', array_reverse(explode('-', $s)));
        $dates = $date($period['start_date']).' – '.$date($period['end_date']);
        $days = (int) ($period['days'] ?? 7);
        $label = $days === 7 ? 'tuần' : ($days === 1 ? 'ngày' : 'trong kỳ');
        $body = '';
        $lastListId = self::BULLET_LIST;
        if ($company !== null) {
            $body = $this->heading('Tổng kết công việc '.$label, $dates);
            if ($context !== null) {
                $body .= $this->p($context);
            }
            if (isset($company['sales_metrics'])) {
                $body .= $this->salesMetrics($company['sales_metrics']);
            }
            $result = $company['result'] ?? [];
            $body .= $this->claimSection('1. Kết quả trong kỳ', [...($result['overview'] ?? []), ...($result['highlights'] ?? [])], 'Chưa có kết quả được tổng hợp trong bản này.')
                .$this->claimSection('2. Công việc đang tiếp tục', $result['ongoing'] ?? [], 'Chưa ghi nhận công việc đang tiếp tục trong bản này.')
                .$this->claimSection('3. Vướng mắc cần theo dõi', [...($result['attention'] ?? []), ...($result['support'] ?? [])], 'Chưa ghi nhận vướng mắc cần theo dõi trong bản này.')
                .$this->clarifications($result['uncertainties'] ?? [], [])
                .$this->decisions($result['recommendations'] ?? [], ++$lastListId);
        }
        foreach ($employees as $person) {
            $body .= $this->heading('Báo cáo '.$label.' của '.$person['name'], $dates, newPage: $body !== '');
            if ($company === null && $context !== null) {
                $body .= $this->p($context);
            }
            if ($person['department_name'] ?? null) {
                $body .= $this->p($person['department_name']);
            }
            if (isset($person['sales_metrics'])) {
                $body .= $this->salesMetrics($person['sales_metrics']);
            } elseif (isset($person['weekly_revenue'])) {
                $body .= $this->p('Doanh thu cá nhân trong tuần', 'H2').$this->p($person['weekly_revenue']['display']);
            }
            if (($person['status'] ?? null) !== 'completed') {
                $body .= $this->p($this->status($person));
            }
            if (($person['result'] ?? null) !== null || ! empty($person['work_groups']) || ! empty($person['work_totals'])) {
                $body .= $this->employeeContent($person, ++$lastListId);
            } elseif (($person['status'] ?? null) === 'completed') {
                $body .= $this->p($this->status($person));
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'kps-weekly-word-');
        if ($path === false) {
            throw new RuntimeException('Không thể tạo tệp Word.');
        }
        try {
            $zip = new ZipArchive;
            if (! copy(resource_path('weekly-report/template.docx'), $path) || $zip->open($path) !== true) {
                throw new RuntimeException('Không thể mở mẫu Word.');
            }
            $this->fillPart($zip, 'word/document.xml', '<!--REPORT_BODY-->', $body);
            $lists = '';
            for ($id = self::BULLET_LIST + 1; $id <= $lastListId; $id++) {
                $lists .= '<w:num w:numId="'.$id.'"><w:abstractNumId w:val="1"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="1"/></w:lvlOverride></w:num>';
            }
            $this->fillPart($zip, 'word/numbering.xml', '<!--DECISION_LISTS-->', $lists);
            if (! $zip->close()) {
                throw new RuntimeException('Không thể ghi tệp Word.');
            }
            $name = ($days === 7 ? 'KPS_Bao_cao_tuan_' : 'KPS_Tong_hop_bao_cao_').$period['start_date'].'_'.$period['end_date'].'.docx';

            return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    private function isSalesMetric(string $label): bool
    {
        return preg_match('/^(?:tổng\s+)?(?:doanh\s*(?:thu|số)|(?:số(?:\s*lượng)?\s*)?(?:sản phẩm|sp|hàng)\s+(?:đã\s+)?bán|(?:đã\s+)?bán\s+(?:được|ra|hàng|sản phẩm|sp)|tiêu thụ)/iu', trim($label)) === 1;
    }

    private function salesNumber(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole);

        return $whole.($fraction === '' ? '' : ','.$fraction);
    }

    private function salesMetrics(array $sales): string
    {
        $xml = $this->p('Số liệu bán hàng từ báo cáo', 'H2');
        $xml .= $this->p('Tính trực tiếp từ '.$sales['report_count'].' báo cáo đã chốt của bản này. Số không được báo cáo không được coi là 0.');
        foreach (['revenue' => 'Tổng doanh thu đã báo cáo', 'quantity' => 'Tổng số lượng đã bán'] as $key => $label) {
            $metric = $sales[$key];
            $value = $metric['status'] === 'confirmed' && $metric['value'] !== null
                ? $this->salesNumber($metric['value']).' '.($key === 'revenue' ? 'đồng' : $metric['unit'])
                : ($metric['status'] === 'not_reported' ? 'Chưa có số liệu' : 'Chưa đủ căn cứ để chốt tổng');
            $xml .= $this->p($label.': '.$value);
            $xml .= $this->p('Có số liệu trong '.$metric['source_report_count'].'/'.$sales['report_count'].' báo cáo nguồn.');
            if ($key === 'quantity' && $metric['status'] !== 'confirmed' && $metric['breakdown']) {
                $xml .= $this->p('Số đã xác định theo từng đơn vị, chưa cộng gộp: '.implode('; ', array_map(
                    fn ($row) => $this->salesNumber($row['value']).' '.$row['unit'], $metric['breakdown'])));
            }
            foreach ($metric['issues'] as $issue) {
                $xml .= $this->p('Cần đối chiếu báo cáo #'.$issue['report_id'].' ngày '.$issue['date'].': '.$issue['quote']);
            }
        }

        return $xml;
    }

    private function fillPart(ZipArchive $zip, string $part, string $marker, string $replacement): void
    {
        $template = $zip->getFromName($part);
        if ($template === false || ! str_contains($template, $marker)
            || ! $zip->addFromString($part, str_replace($marker, $replacement, $template))) {
            throw new RuntimeException('Không thể ghi tệp Word.');
        }
    }

    private function heading(string $title, string $period, bool $newPage = false): string
    {
        return $this->p('KIM PHỤC SẮC', 'Brand', pageBreakBefore: $newPage).$this->p($title, 'Title').$this->p($period);
    }

    private function status(array $employee): string
    {
        return match ($employee['status'] ?? null) {
            'no_data' => 'Không có báo cáo trong kỳ.',
            'completed' => 'Chưa ghi nhận kết quả nổi bật.',
            default => 'Phần tổng hợp của nhân viên chưa hoàn tất.',
        };
    }

    private function quantityTable(array $rows, bool $grouped): string
    {
        if (! $rows) {
            return '';
        }
        $labelWidth = $grouped ? 3250 : 6200;
        $valueWidth = 9386 - $labelWidth;
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9386" w:type="dxa"/><w:tblBorders>'
            .'<w:bottom w:val="single" w:sz="4" w:color="D9D9D9"/><w:insideH w:val="single" w:sz="4" w:color="D9D9D9"/></w:tblBorders>'
            .'<w:tblCellMar><w:top w:w="50" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="30" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar>'
            .'</w:tblPr><w:tblGrid><w:gridCol w:w="'.$labelWidth.'"/><w:gridCol w:w="'.$valueWidth.'"/></w:tblGrid>';
        array_unshift($rows, [$this->p('Số lượng ghi rõ trong báo cáo', 'TableHeader'), $this->p('Số lượng', 'TableHeader')]);
        foreach ($rows as $index => $row) {
            $xml .= '<w:tr>'.($index === 0 ? '<w:trPr><w:tblHeader/></w:trPr>' : '');
            foreach ($row as $column => $paragraph) {
                $width = $column === 0 ? $labelWidth : $valueWidth;
                $color = $index === 0 ? '<w:shd w:val="clear" w:fill="8B633A"/>' : '';
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'.$color.'</w:tcPr>'.$paragraph.'</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml.'</w:tbl>'.$this->p('Chỉ cộng các ghi nhận có số lượng và phạm vi rõ. Đầu việc không ghi số lượng không được coi là 0; số trên có thể chưa bao gồm toàn bộ kết quả trong kỳ.');
    }

    private function employeeContent(array $person, int $decisionList): string
    {
        $result = $person['result'] ?? [];
        $groups = $person['work_groups'] ?? [];
        $xml = $this->p('Tổng hợp từ báo cáo', 'H2');
        foreach ($groups as $group) {
            $xml .= $this->p($group['title'], 'GroupTitle').$this->p($group['text'], 'GroupBody');
        }
        $rows = $unclear = [];
        foreach ($person['work_totals'] ?? [] as $metric) {
            if (isset($person['sales_metrics']) && $this->isSalesMetric($metric['metric'])) {
                continue;
            }
            $value = $metric['total'] ?? null;
            if (($metric['status'] ?? null) !== 'confirmed' || ! is_numeric($value) || ! is_finite((float) $value) || $value < 0) {
                $unclear[] = $metric;

                continue;
            }
            if (! isset($person['weekly_figures'])) {
                $amount = rtrim(rtrim(number_format($value, 6, ',', '.'), '0'), ',');
                $rows[] = [$this->p($metric['metric']), $this->p(trim($amount.' '.$metric['unit']))];
            }
        }
        foreach ($person['weekly_figures'] ?? [] as $figure) {
            if (isset($person['sales_metrics']) && $this->isSalesMetric($figure['label'])) {
                continue;
            }
            $rows[] = [$this->p($figure['label']), $this->p($figure['text'])];
        }
        $xml .= $this->quantityTable($rows, isset($person['weekly_figures']));
        if (($person['status'] ?? null) !== 'completed' && ! empty($person['work_totals'])) {
            $xml .= $this->p('Số tổng hiện chỉ dùng các phần AI đã đọc thành công; chưa đại diện đầy đủ cho kỳ này.');
        }

        return $xml.$this->clarifications($result['uncertainties'] ?? [], $unclear)
            .$this->claimSection('Nhận xét', [...($result['overview'] ?? []), ...($result['highlights'] ?? []),
                ...($result['ongoing'] ?? []), ...($result['attention'] ?? []), ...($result['support'] ?? [])], 'Chưa có nhận xét AI cho bản tổng hợp này.')
            .$this->decisions($result['recommendations'] ?? [], $decisionList);
    }

    private function clarifications(array $claims, array $metrics): string
    {
        $xml = $this->p('Cần làm rõ', 'H2');
        $seenSources = [];
        foreach ($metrics as $metric) {
            $entries = $metric['entries'] ?? [];
            $basis = array_column($entries, 'basis');
            $reason = in_array('cumulative', $basis, true)
                ? 'Có số lũy kế; chưa thể cộng như kết quả phát sinh riêng.'
                : (in_array('unclear', $basis, true)
                    ? 'Chưa rõ đơn vị, phạm vi hoặc kết quả có độc lập; cần đối chiếu nguồn trước khi chốt tổng.'
                    : 'Các ghi nhận có thể chồng lấp hoặc nhắc lại cùng một kết quả; cần đối chiếu để tránh cộng trùng.');
            $xml .= $this->p($metric['metric'].($metric['unit'] === '' ? '' : ' ('.$metric['unit'].')').': '.$reason, 'ClaimBullet', listId: self::BULLET_LIST);
            foreach ($entries as $entry) {
                $source = $entry['report_id'].':'.$entry['item_id'].':'.$entry['quote'];
                if (isset($seenSources[$source])) {
                    continue;
                }
                $seenSources[$source] = true;
                $xml .= $this->p('Nguồn báo cáo #'.$entry['report_id'].', đầu việc #'.$entry['item_id'].': '.$entry['quote']);
            }
        }

        return $xml.$this->claimList($claims).(! $claims && ! $metrics ? $this->p('Chưa ghi nhận nội dung cần làm rõ trong kết quả này.') : '');
    }

    private function claimSection(string $heading, array $claims, string $empty): string
    {
        return $this->p($heading, 'H2').($claims ? $this->claimList($claims) : $this->p($empty));
    }

    private function claimList(array $claims): string
    {
        $xml = '';
        foreach ($claims as $claim) {
            $xml .= $this->p($claim['text'], 'ClaimBullet', listId: self::BULLET_LIST);
        }

        return $xml;
    }

    private function decisions(array $claims, int $decisionList): string
    {
        $xml = $this->p('4. Việc cần xem xét và quyết định', 'H2');
        if (! $claims) {
            return $xml.$this->p('Chưa có đề xuất hỗ trợ AI cho bản tổng hợp này.');
        }
        foreach ($claims as $claim) {
            $fields = '';
            foreach (['rationale' => 'Căn cứ', 'impact' => 'Ảnh hưởng', 'action' => 'Hành động đề xuất',
                'expected_outcome' => 'Kết quả mong đợi', 'verification' => 'Cách kiểm chứng', 'decision_needed' => 'Quyết định cần quản lý'] as $field => $label) {
                if (isset($claim[$field]) && $claim[$field] !== '') {
                    $fields .= $this->p($claim[$field], 'DecisionField', label: $label, listId: self::BULLET_LIST);
                }
            }
            $hasPriority = isset($claim['priority']);
            $xml .= $this->p($claim['text'], 'DecisionTitle', keepNext: $hasPriority || $fields !== '', listId: $decisionList);
            if ($hasPriority) {
                $xml .= $this->p($claim['priority'] === 'high' ? 'Ưu tiên cao' : 'Ưu tiên bình thường', 'DecisionPriority', keepNext: $fields !== '');
            }
            $xml .= $fields;
        }

        return $xml;
    }

    private function p(string $text, string $style = 'Normal', ?string $label = null, bool $keepNext = false, bool $pageBreakBefore = false, ?int $listId = null): string
    {
        $prefix = $label === null ? '' : '<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">'.$this->escape($label).' · </w:t></w:r>';
        $lines = preg_split('/\R/u', $text);
        $runs = array_map(fn ($line) => '<w:t xml:space="preserve">'.$this->escape($line).'</w:t>', $lines);

        $pagination = ($keepNext ? '<w:keepNext/>' : '').($pageBreakBefore ? '<w:pageBreakBefore/>' : '');

        $level = $style === 'DecisionField' ? 1 : 0;
        $numbering = $listId === null ? '' : '<w:numPr><w:ilvl w:val="'.$level.'"/><w:numId w:val="'.$listId.'"/></w:numPr>';

        return '<w:p><w:pPr><w:pStyle w:val="'.$style.'"/>'.$pagination.$numbering.'</w:pPr>'.$prefix.'<w:r>'
            .implode('<w:br/>', $runs).'</w:r></w:p>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars(preg_replace('/[^\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}\t\r\n]/u', '', $text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
