<?php

namespace App\Services\AI;

/** Summary-only constraints; employee contracts and their paid cache stay unchanged. */
final class WorkReportSummaryContract
{
    public const VERSION = 'summary-output-v1';

    public static function settings(): array
    {
        return ['summary_contract_version' => self::VERSION,
            'summary_schema_hash' => WorkReportSnapshot::hash(self::schema()),
            'summary_instructions_hash' => hash('sha256', self::instructions())];
    }

    public static function supported(array $settings): bool
    {
        $expected = self::settings();
        // Frozen, pre-upgrade runs keep their original request identity.
        if (array_intersect_key($settings, $expected) === []) {
            return true;
        }
        foreach ($expected as $key => $value) {
            if (! is_string($settings[$key] ?? null) || ! hash_equals($value, $settings[$key])) {
                return false;
            }
        }

        return true;
    }

    public static function enabled(array $settings): bool
    {
        return ($settings['summary_contract_version'] ?? null) === self::VERSION;
    }

    public static function schema(): array
    {
        $schema = WorkReportAnalysisOutput::schema();
        foreach (['work_groups', 'quantity_observations'] as $field) {
            $schema['properties'][$field]['maxItems'] = 0;
        }
        foreach (WorkReportAnalysisOutput::SECTIONS as $section) {
            $claim = &$schema['properties'][$section]['items']['properties'];
            $schema['properties'][$section]['maxItems'] = 12;
            $claim['text']['pattern'] = '\\S';
            $claim['text']['description'] = 'Non-empty text, at most 2000 UTF-8 bytes.';
            $claim['evidence']['minItems'] = 1;
            $claim['evidence']['maxItems'] = 12;
            if ($section === 'recommendations') {
                foreach (WorkReportDecision::FIELDS as $field) {
                    $claim[$field]['description'] = 'At most 2000 UTF-8 bytes.';
                }
                foreach (['action', 'expected_outcome'] as $field) {
                    $claim[$field]['pattern'] = '\\S';
                }
            }
            unset($claim);
        }

        return $schema;
    }

    public static function instructions(): string
    {
        return 'Quy cách riêng cho bước tổng hợp công ty, lô tổng hợp và consolidation: work_groups và quantity_observations luôn là []. Mỗi phần có tối đa 12 ý; mỗi ý có 1–12 evidence. text và mỗi trường đề xuất tối đa 2000 byte UTF-8; viết gọn trong giới hạn này, không cắt dẫn chứng hay thay đổi dữ kiện. recommendations phải có action và expected_outcome không rỗng; các trường khác được để trống nếu không có thông tin riêng. Chi tiết công việc cá nhân vẫn được giữ trong bản nhân viên.';
    }
}
