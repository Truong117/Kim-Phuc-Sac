<?php

namespace Tests\Unit;

use App\Models\MailConnection;
use App\Services\Mail\Gmail\GmailApiTransport;
use App\Services\Mail\Gmail\GmailConfiguration;
use App\Services\Mail\Gmail\GmailTokenStore;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\OutboundMail;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class WebsiteLeadMimeTest extends TestCase
{
    private function transport(): GmailApiTransport
    {
        Http::preventStrayRequests();
        $tokens = Mockery::mock(GmailTokenStore::class);
        $tokens->shouldReceive('accessToken')->once()->andReturn('test-token');

        return new GmailApiTransport($tokens, new GmailConfiguration);
    }

    public function test_one_gmail_request_contains_the_designated_sale_and_shared_cc_and_preserves_before_send(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'gmail-receipt'])]);
        $guardCalled = false;
        $mail = new OutboundMail('website-test-1', 'kimphucsac@gmail.com', 'Kim Phục Sắc', 'sale@example.test', '[KPS WEB] Tư vấn', 'Nội dung thử', beforeSend: function () use (&$guardCalled): void {
            $guardCalled = true;
        }, ccEmails: ['kimphucsac@gmail.com']);
        $this->assertSame('gmail-receipt', $this->transport()->send(new MailConnection, $mail));
        $this->assertTrue($guardCalled);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'));

            return str_contains($mime, 'To: sale@example.test')
                && str_contains($mime, 'Cc: kimphucsac@gmail.com')
                && ! str_contains($mime, 'Bcc:');
        });
    }

    public function test_ambiguous_provider_outcome_is_not_automatically_retried(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 503)]);
        try {
            $this->transport()->send(new MailConnection, new OutboundMail('website-test-2', 'kimphucsac@gmail.com', 'KPS', 'sale@example.test', 'Test', 'Test'));
            $this->fail('An ambiguous Gmail outcome must require review.');
        } catch (MailDeliveryException $e) {
            $this->assertSame('unknown', $e->outcome);
        }
        Http::assertSentCount(1);
    }

    public function test_cc_deduplicates_the_to_address_and_repeated_addresses(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response(['id' => 'gmail-self-copy-receipt'])]);
        $this->transport()->send(new MailConnection, new OutboundMail(
            'website-self-copy', 'kimphucsac@gmail.com', 'KPS', 'kimphucsac@gmail.com', 'Test', 'Test',
            ccEmails: ['kimphucsac@gmail.com', 'KIMPHUCSAC@gmail.com', 'other@example.test', 'other@example.test'],
        ));
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'));
            $headers = explode("\r\n\r\n", $mime, 2)[0];

            return str_contains($headers, 'To: kimphucsac@gmail.com')
                && str_contains($headers, 'Cc: other@example.test')
                && ! str_contains($headers, 'Cc: kimphucsac@gmail.com')
                && substr_count($headers, 'other@example.test') === 1;
        });
    }

    public function test_definite_rate_limit_is_classified_as_retryable_without_retrying_inside_transport(): void
    {
        Http::fake(['https://gmail.googleapis.com/*' => Http::response([], 429)]);
        try {
            $this->transport()->send(new MailConnection, new OutboundMail('website-test-3', 'kimphucsac@gmail.com', 'KPS', 'sale@example.test', 'Test', 'Test'));
            $this->fail('A Gmail rate limit must be exposed to the durable outbox.');
        } catch (MailDeliveryException $e) {
            $this->assertSame('retry', $e->outcome);
        }
        Http::assertSentCount(1);
    }
}
