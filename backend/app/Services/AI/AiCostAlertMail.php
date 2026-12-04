<?php

namespace App\Services\AI;

final class AiCostAlertMail
{
    public static function money(int $value): string
    {
        return number_format($value / 1000000, 2, ',', '.').' USD';
    }

    public function build(string $kind, array $metrics): array
    {
        $origin = rtrim((string) config('kps_mail.frontend_url'), '/');
        abort_unless(filter_var($origin, FILTER_VALIDATE_URL) && parse_url($origin, PHP_URL_SCHEME) === 'https', 409, 'AI_COST_ALERT_FRONTEND_REQUIRED');
        $title = $kind === 'spike' ? 'Chi phí AI tăng bất thường' : ($kind === 'balance_critical' ? 'Số dư AI ước tính còn rất thấp' : 'Số dư AI ước tính còn thấp');
        $lines = ['Kính gửi Admin và Trợ lý,', mb_strtoupper($title), 'Môi trường: '.config('app.env').' · Ngày '.$metrics['date'].' · Giờ Việt Nam.'];
        if ($kind === 'spike') {
            $lines[] = 'Chi phí ngày đã ghi nhận: '.self::money($metrics['today_microusd']).'.';
            $lines[] = 'Trong đó chưa có đủ usage: '.self::money($metrics['uncertain_today_microusd']).'. Dự phòng đang chạy: '.self::money($metrics['reserved_microusd']).' (chưa cộng vào chi phí ngày).';
            $lines[] = 'Trung bình 7 ngày trước: '.self::money($metrics['baseline_microusd']).' mỗi ngày ('.$metrics['baseline_active_days'].' ngày có chi phí).';
            $lines[] = 'Ngưỡng cảnh báo của ngày: '.self::money($metrics['trigger_microusd']).'.'
                .($metrics['baseline_active_days'] < 3 ? ' Chưa đủ 3 ngày có chi phí để so sánh; đang dùng ngưỡng USD tối thiểu.' : '');
            $lines[] = 'Đây là dấu hiệu cần kiểm tra, chưa phải kết luận có lượt gọi trùng. Có thể có kỳ báo cáo hoặc dữ liệu mới.';
        }
        if ($metrics['balance'] !== null) {
            $balance = $metrics['balance'];
            $lines[] = 'Ngưỡng nhắc số dư khả dụng ước tính: '.self::money($metrics['balance_warning_microusd']).'; ngưỡng rất thấp: '.self::money($metrics['balance_critical_microusd']).'.';
            $lines[] = 'SỐ DƯ ƯỚC TÍNH — KHÔNG ĐỒNG BỘ TRỰC TIẾP TỪ OPENAI BILLING';
            $lines[] = 'Mốc số dư theo dõi: '.self::money($balance['checkpoint_microusd']).' lúc '.$balance['recorded_at_local'].'.';
            $lines[] = 'Chi phí ghi nhận sau mốc: '.self::money($balance['spent_since_microusd']).'. Khoản chưa đủ usage kể từ đối chiếu Billing gần nhất: '.self::money($balance['uncertain_microusd']).'.';
            if (($balance['verified_at_local'] ?? null) !== null) {
                $lines[] = 'Đối chiếu Billing gần nhất: '.self::money($balance['verified_balance_microusd']).' lúc '.$balance['verified_at_local'].'.';
            }
            $lines[] = 'Còn lại trước dự phòng: '.self::money($balance['remaining_microusd']).'.';
            $lines[] = 'Dự phòng lượt đang chạy: '.self::money($balance['reserved_microusd']).'; khả dụng ước tính sau dự phòng: '.self::money($balance['available_microusd']).'.';
        }
        $lines[] = 'Xem chi phí và đối chiếu lại số dư: '.$origin.'/ai/costs';
        $lines[] = 'Sau khi nạp tiền trên OpenAI Billing, dùng Ghi nhận nạp thêm trong ví KPS. Khi cần sửa chênh lệch, dùng Đối chiếu số dư Billing và nhập tổng số dư thực tế. Mốc thủ công không theo dõi được ứng dụng khác, credit hết hạn, hoàn tiền hoặc điều chỉnh của OpenAI.';
        $lines[] = 'Cảnh báo không dừng xử lý AI. Cơ chế chặn gọi lặp và hạn mức hiện có vẫn hoạt động. Thư được tổng hợp từ dữ liệu đã lưu, không gọi model AI.';

        return ['subject' => '[KPS] '.$title, 'body' => implode("\n\n", $lines)];
    }
}
