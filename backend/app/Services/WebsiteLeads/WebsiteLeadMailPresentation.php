<?php

namespace App\Services\WebsiteLeads;

use App\Models\WebsiteLead;

/** Plain customer fields are escaped; only the server-owned detail URL becomes a link. */
final class WebsiteLeadMailPresentation
{
    public static function render(WebsiteLead $lead, string $code, ?string $url): string
    {
        $escape = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = '';
        foreach (['Mã yêu cầu' => $code, 'Họ tên' => $lead->name, 'Điện thoại' => $lead->phone,
            'Sản phẩm quan tâm' => $lead->product_name,
            'Thời gian gửi' => $lead->submitted_at->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i')] as $label => $value) {
            $rows .= '<tr><th align="left" valign="top" style="padding:10px 12px 10px 0;width:140px;border-bottom:1px solid #eee8df;color:#6b6259;font-size:14px;font-weight:400;">'.$escape($label).'</th>'
                .'<td valign="top" style="padding:10px 0;border-bottom:1px solid #eee8df;color:#30261e;font-size:15px;overflow-wrap:anywhere;word-break:break-word;">'.$escape((string) $value).'</td></tr>';
        }
        $parts = $url === null ? false : parse_url($url);
        // A renderer must also fail closed if called without the service URL validator.
        $safeUrl = is_array($parts) && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && (($parts['scheme'] ?? '') === 'https' || (app()->environment(['testing', 'local']) && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true)));
        $button = $safeUrl ? '<p style="margin:28px 0 10px;"><a href="'.$escape($url).'" target="_blank" rel="noopener noreferrer" style="display:inline-block;padding:14px 22px;border-radius:8px;background:#73502e;color:#ffffff;font-size:15px;font-weight:700;text-decoration:none;">Mở yêu cầu tư vấn</a></p><p style="margin:0;color:#736b62;font-size:13px;">Bạn cần đăng nhập hệ thống nội bộ để xem và cập nhật hồ sơ.</p>' : '';
        $test = $lead->is_test ? '<p style="margin:0 0 20px;padding:12px;background:#fff4d6;color:#724c13;font-size:14px;font-weight:700;">DỮ LIỆU THỬ NGHIỆM – KHÔNG LIÊN HỆ KHÁCH.</p>' : '';

        return '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'"></head>'
            .'<body style="margin:0;background:#f7f4ef;font-family:Arial,Helvetica,sans-serif;line-height:1.6;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;border-collapse:collapse;background:#ffffff;border-top:4px solid #73502e;"><tr><td style="padding:28px 24px;">'
            .'<p style="margin:0 0 8px;color:#73502e;font-size:12px;font-weight:700;letter-spacing:1px;">KIM PHỤC SẮC</p><h1 style="margin:0 0 20px;color:#30261e;font-size:24px;line-height:1.4;">Có yêu cầu tư vấn mới từ website</h1>'
            .$test.'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">'.$rows.'</table>'.$button
            .'</td></tr></table></td></tr></table></body></html>';
    }
}
