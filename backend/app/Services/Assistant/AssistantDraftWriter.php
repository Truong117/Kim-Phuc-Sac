<?php

namespace App\Services\Assistant;

use App\Models\User;

/**
 * Terra composes a short draft from approved Vietnamese clauses. Each slot
 * has a closed vocabulary. Only KPS inserts the verified facts into the text.
 */
final class AssistantDraftWriter
{
    public function compose(User $user, string $requestId, array $selection, array $source): array
    {
        $choices = match ($selection['type']) {
            'meeting' => $this->meeting($source['slots']),
            'tasks' => $this->tasks($source['slots']),
            'reminder' => $this->reminder($selection['tone']),
        };
        $properties = [];
        foreach ($choices as $key => $sentences) {
            $properties[$key] = ['type' => 'string', 'enum' => $sentences];
        }
        $schema = [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => $properties, 'required' => array_keys($properties),
        ];
        $instructions = 'Soạn bản nháp ngắn bằng tiếng Việt, chọn từng câu trong tập câu được duyệt. '
            .'Ưu tiên rõ nghĩa, tự nhiên, đúng giọng văn, tránh lặp từ giữa các câu. '
            .'Dựa vào dữ kiện được cung cấp. Giữ nguyên chỗ trống và ký hiệu trong ngoặc để hệ thống điền.';

        $answer = app(AssistantAi::class)->run($user, 'draft', $requestId, $instructions, ['facts' => $source['facts']], $schema);
        abort_unless(count($answer) === count($choices), 503);
        $lines = [];
        foreach ($choices as $key => $sentences) {
            $line = $answer[$key] ?? null;
            abort_unless(in_array($line, $sentences, true), 503);
            $lines[] = strtr($line, $source['slots']);
        }

        return $lines;
    }

    private function meeting(array $slots): array
    {
        $complete = $slots['{missing}'] === '0';
        $closing = match (true) {
            $complete && isset($slots['{cutoff}']) => ['Giờ khóa báo cáo là {cutoff}.', 'Báo cáo sẽ khóa lúc {cutoff}.'],
            $complete => ['Đề nghị rà soát nội dung báo cáo.', 'Có thể chuyển sang bước đối chiếu nội dung.'],
            isset($slots['{cutoff}']) => [
                'Đề nghị kiểm tra lại trước {cutoff}.',
                'Vui lòng rà soát các báo cáo còn thiếu trước giờ khóa {cutoff}.',
            ],
            default => ['Đề nghị rà soát các báo cáo còn thiếu.', 'Vui lòng kiểm tra lại tình hình lưu báo cáo.'],
        };

        return [
            'summary' => ['Đã có {saved} người lưu báo cáo.', 'Toàn công ty có {saved} người đã lưu báo cáo.'],
            'remaining' => $complete
                ? ['Không còn ai chưa lưu báo cáo.', 'Số người chưa lưu báo cáo là {missing}.']
                : ['Còn {missing} người chưa lưu.', 'Hiện còn {missing} người chưa lưu báo cáo.'],
            'next' => $closing,
        ];
    }

    private function tasks(array $slots): array
    {
        $choices = ['summary' => [
            'Tôi đang theo dõi {count} việc chưa hoàn tất.',
            'Phần tiến độ này gồm {count} việc cá nhân đang mở.',
        ]];
        if (isset($slots['{today}'])) {
            $choices['today'] = ['Hạn hôm nay gồm {today}.', 'Trong nhóm đến hạn hôm nay có {today}.'];
        }
        if (isset($slots['{overdue}'])) {
            $choices['overdue'] = ['Nhóm quá hạn có {overdue}.', 'Trong số việc đã quá hạn có {overdue}.'];
        }
        $choices['next'] = isset($slots['{overdue}'])
            ? ['Đề nghị ưu tiên rà soát việc quá hạn.', 'Nên kiểm tra lại tiến độ các việc trễ hạn.']
            : ['Đề nghị rà lại tiến độ trước khi kết thúc ngày.', 'Nên đối chiếu tiến độ với hạn xử lý.'];

        return $choices;
    }

    private function reminder(string $tone): array
    {
        if ($tone === 'friendly') {
            return [
                'hello' => ['Chào [khách hàng]!', 'KPS xin chào [khách hàng]!'],
                'appointment' => ['KPS nhắc bạn về lịch hẹn lúc [thời gian] nhé.', 'Bạn có lịch hẹn với KPS vào [thời gian].'],
                'confirm' => ['Bạn xác nhận giúp KPS nhé!', 'Bạn có thể đến theo lịch hẹn này không?'],
            ];
        }

        return [
            'hello' => ['Kính chào [khách hàng].', 'KPS xin chào [khách hàng].'],
            'appointment' => ['KPS xin nhắc lịch hẹn vào [thời gian].', 'KPS xin nhắc quý khách về lịch hẹn lúc [thời gian].'],
            'confirm' => ['Quý khách vui lòng xác nhận giúp KPS.', 'Mong quý khách phản hồi để KPS xác nhận lịch hẹn.'],
        ];
    }
}
