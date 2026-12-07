<?php

namespace App\Services\AI;

/** Management proposals remain suggestions, never assigned tasks or verified outcomes. */
final class WorkReportDecision
{
    public const FIELDS = ['rationale', 'impact', 'action', 'expected_outcome', 'verification', 'decision_needed'];

    public static function schema(array $claim): array
    {
        $claim['properties']['priority'] = ['type' => 'string', 'enum' => ['high', 'normal']];
        foreach (self::FIELDS as $field) {
            $claim['properties'][$field] = ['type' => 'string'];
        }
        $claim['required'] = array_keys($claim['properties']);

        return $claim;
    }

    public static function validate(array $claim, bool $currentContract, bool $conciseWeekly = false, string $location = 'recommendations'): void
    {
        $fields = ['text', 'evidence', 'priority', ...self::FIELDS];
        // Historic results stay readable/validatable without inventing missing reasoning.
        if (! $currentContract && count($claim) === 2 && ! array_diff(array_keys($claim), ['text', 'evidence'])) {
            return;
        }
        if (array_diff(array_keys($claim), $fields) || array_diff($fields, array_keys($claim))
            || ! in_array($claim['priority'] ?? null, ['high', 'normal'], true)) {
            throw new WorkReportOutputException('invalid_decision_fields_or_priority', $location);
        }
        $requiredText = $conciseWeekly ? ['action', 'expected_outcome'] : array_diff(self::FIELDS, ['decision_needed']);
        foreach (self::FIELDS as $field) {
            if (! is_string($claim[$field]) || strlen($claim[$field]) > 2000
                || (in_array($field, $requiredText, true) && trim($claim[$field]) === '')) {
                throw new WorkReportOutputException(! is_string($claim[$field]) ? 'expected_string'
                    : (strlen($claim[$field]) > 2000 ? 'text_exceeds_2000_bytes' : 'non_empty_text_required'), $location.'.'.$field);
            }
        }
    }

    public static function fake(array $claim, bool $conciseWeekly = false): array
    {
        return [...$claim, 'priority' => 'normal',
            'rationale' => $conciseWeekly ? '' : 'Nguồn báo cáo ghi nhận công việc đang vướng mắc.',
            'impact' => $conciseWeekly ? '' : 'Chưa đủ thông tin để xác định mức ảnh hưởng của vướng mắc.',
            'action' => 'Trao đổi với người báo cáo về nguyên nhân và hỗ trợ cần thiết.',
            'expected_outcome' => 'Làm rõ trở ngại và bước xử lý phù hợp.',
            'verification' => $conciseWeekly ? '' : 'Đối chiếu câu trả lời với cập nhật tiếp theo của chính công việc này.',
            'decision_needed' => ''];
    }
}
