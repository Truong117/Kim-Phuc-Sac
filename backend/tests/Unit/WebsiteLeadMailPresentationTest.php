<?php

namespace Tests\Unit;

use App\Models\WebsiteLead;
use App\Services\WebsiteLeads\WebsiteLeadMailPresentation;
use Tests\TestCase;

class WebsiteLeadMailPresentationTest extends TestCase
{
    private function lead(): WebsiteLead
    {
        return new WebsiteLead(['name' => '<img src=x onerror="alert(1)">', 'phone' => '0901234567',
            'product_name' => 'Serum & <script>alert(1)</script> https://untrusted.example.test',
            'submitted_at' => '2026-12-15T08:00:00Z', 'is_test' => true]);
    }

    public function test_customer_fields_are_escaped_and_only_the_server_detail_url_is_linked(): void
    {
        $url = 'https://internal.example.test/website-leads/42';
        $html = WebsiteLeadMailPresentation::render($this->lead(), 'TV-000042', $url);
        $this->assertStringContainsString('Mở yêu cầu tư vấn', $html);
        $this->assertStringContainsString('href="'.$url.'"', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
        $this->assertStringContainsString('Serum &amp; &lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('href="https://untrusted.example.test', $html);
        $this->assertSame(1, substr_count($html, '<a '));
        $this->assertStringContainsString('DỮ LIỆU THỬ NGHIỆM', $html);
    }

    public function test_an_absent_or_unsafe_url_never_creates_an_email_link(): void
    {
        foreach ([null, 'javascript:alert(1)', 'ftp://localhost/website-leads/42', 'https://user:pass@example.test/x', 'https://example.test/x?unsafe=1'] as $url) {
            $html = WebsiteLeadMailPresentation::render($this->lead(), 'TV-000042', $url);
            $this->assertStringNotContainsString('<a ', $html);
            $this->assertStringContainsString('TV-000042', $html);
        }
    }

    public function test_production_rejects_loopback_http_links_and_does_not_invent_a_test_notice(): void
    {
        app()->instance('env', 'production');
        $lead = $this->lead();
        $lead->is_test = false;
        $html = WebsiteLeadMailPresentation::render($lead, 'TV-000042', 'http://localhost/website-leads/42');
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('DỮ LIỆU THỬ NGHIỆM', $html);
    }
}
