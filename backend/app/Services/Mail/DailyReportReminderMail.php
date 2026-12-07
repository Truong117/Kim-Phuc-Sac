<?php

namespace App\Services\Mail;

use App\Services\ReportClock;

final class DailyReportReminderMail
{
    public function __construct(private readonly ReportClock $clock) {}

    /** Same report date, cutoff and first-party link for real and explicitly labeled test mail. */
    public function build(string $date, bool $test = false): array
    {
        $cutoff = $this->clock->cutoffForDate($date);
        $origin = rtrim((string) config('kps_mail.frontend_url'), '/');
        abort_unless(filter_var($origin, FILTER_VALIDATE_URL) && parse_url($origin, PHP_URL_SCHEME) === 'https'
            && ! parse_url($origin, PHP_URL_USER) && ! parse_url($origin, PHP_URL_QUERY) && ! parse_url($origin, PHP_URL_FRAGMENT), 409, 'REPORT_REMINDER_FRONTEND_URL_REQUIRED');
        $displayDate = $this->clock->inBusinessTimezone($cutoff)->format('d/m/Y');
        $time = $this->clock->inBusinessTimezone($cutoff)->format('H:i');
        $body = implode("\n\n", array_filter(['Chào anh/chị,',
            $test ? 'GỬI THỬ — Đây là mail thử theo yêu cầu của người quản lý, không xác nhận anh/chị đang thiếu báo cáo và không yêu cầu báo cáo lại.' : null,
            'NHẮC BÁO CÁO NGÀY '.$displayDate,
            $test ? 'Nội dung dưới đây mô phỏng lời nhắc dành cho người chưa lưu báo cáo.' : 'Hệ thống chưa ghi nhận báo cáo công việc của anh/chị ngày '.$displayDate.'.',
            'Vui lòng lưu báo cáo trước '.$time.' ngày '.$displayDate.' (múi giờ '.config('reports.timezone').'). Bản nháp trên thiết bị chưa được tính là đã báo cáo.',
            'Mở báo cáo hôm nay: '.$origin.'/reports/new',
            'Nếu anh/chị vừa lưu báo cáo, vui lòng bỏ qua thư này. Thư chỉ nhắc việc nộp báo cáo, không yêu cầu tất cả công việc phải hoàn thành.',
            app(MailConfiguration::class)->fromName()]));

        return ['subject' => ($test ? '[KPS] [GỬI THỬ] ' : '[KPS] ').'Nhắc báo cáo ngày '.$displayDate.' trước '.$time, 'body' => $body];
    }
}
