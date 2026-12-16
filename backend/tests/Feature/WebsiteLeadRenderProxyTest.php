<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateWordPressLead;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WebsiteLeadRenderProxyTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'kps-api-staging.onrender.com';

    private const KEY = 'render-proxy-fixture';

    // Isolated signing fixture. This is never a staging deployment credential.
    private const SECRET = 'render-proxy-test-signing-key-with-at-least-thirty-two-bytes';

    private array $originalProxies;

    private int $originalHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->originalProxies = Request::getTrustedProxies();
        $this->originalHeaders = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], 0);
        $this->seed(AuthorizationSeeder::class);
        $this->app->instance('env', 'staging');
        config([
            'app.env' => 'staging',
            'environment_safety.database_environment' => 'staging',
            'website_leads.enabled' => true,
            'website_leads.mail_enabled' => false,
            'website_leads.key_id' => self::KEY,
            'website_leads.secret' => self::SECRET,
            'website_leads.source' => 'wordpress_staging',
            'website_leads.organization_code' => 'KPS',
            'website_leads.test_recipient' => 'recipient@example.test',
            'website_leads.trust_render_proxy' => true,
            'website_leads.render_host' => self::HOST,
            'website_leads.trusted_proxies' => ['10.20.0.0/16'],
        ]);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->originalProxies, $this->originalHeaders);
        parent::tearDown();
    }

    private function server(array $overrides = []): array
    {
        $path = '/api/inbound/wordpress/status';
        $timestamp = (string) now()->timestamp;

        return array_replace([
            'HTTP_HOST' => self::HOST,
            'SERVER_NAME' => self::HOST,
            'SERVER_PORT' => 80,
            'HTTPS' => 'off',
            'REMOTE_ADDR' => '10.20.12.34',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_KPS_KEY_ID' => self::KEY,
            'HTTP_X_KPS_TIMESTAMP' => $timestamp,
            'HTTP_X_KPS_SIGNATURE' => hash_hmac('sha256', $timestamp."\nPOST\n".$path."\n".hash('sha256', '{}'), self::SECRET),
        ], $overrides);
    }

    private function signedStatus(array $server = []): TestResponse
    {
        $server = $this->server($server);
        $scheme = $server['HTTPS'] === 'on' ? 'https' : 'http';

        return $this->call('POST', $scheme.'://'.$server['HTTP_HOST'].'/api/inbound/wordpress/status', [], [], [], $server, '{}');
    }

    public function test_opted_in_render_edge_can_forward_https_to_the_signed_status_endpoint(): void
    {
        $this->signedStatus()->assertOk()->assertJsonPath('data.environment', 'staging')
            ->assertJsonPath('data.source', 'wordpress_staging');
        Http::assertNothingSent();
    }

    public function test_explicit_ipv6_loopback_caddy_hop_can_forward_https(): void
    {
        config(['website_leads.trusted_proxies' => ['::1/128']]);
        $this->signedStatus(['REMOTE_ADDR' => '::1'])->assertOk()->assertJsonPath('data.environment', 'staging');
        Http::assertNothingSent();
    }

    #[DataProvider('untrustedForwardingCases')]
    public function test_forwarded_scheme_is_rejected_without_all_explicit_trust_conditions(array $configuration, array $server): void
    {
        config($configuration);
        $this->signedStatus($server)->assertForbidden();
        $this->assertDatabaseCount('website_leads', 0);
        Http::assertNothingSent();
    }

    public static function untrustedForwardingCases(): array
    {
        return [
            'feature opt-in disabled' => [['website_leads.trust_render_proxy' => false], []],
            'wrong request host' => [[], ['HTTP_HOST' => 'attacker.onrender.com']],
            'calling IP outside explicit subnet' => [[], ['REMOTE_ADDR' => '203.0.113.25']],
            'no explicitly trusted subnet' => [['website_leads.trusted_proxies' => []], []],
            'wildcard proxy trust is not accepted' => [['website_leads.trusted_proxies' => ['*']], []],
            'magic remote address trust is not accepted' => [['website_leads.trusted_proxies' => ['REMOTE_ADDR']], []],
            'invalid CIDR is not accepted' => [['website_leads.trusted_proxies' => ['10.20.0.0/129']], []],
            'all IPv4 addresses are not accepted' => [['website_leads.trusted_proxies' => ['0.0.0.0/0']], []],
            'edge says HTTP' => [[], ['HTTP_X_FORWARDED_PROTO' => 'http']],
            'ambiguous HTTPS then HTTP chain' => [[], ['HTTP_X_FORWARDED_PROTO' => 'https, http']],
            'ambiguous repeated HTTPS chain' => [[], ['HTTP_X_FORWARDED_PROTO' => 'https, https']],
            'raw value is not exact lowercase https' => [[], ['HTTP_X_FORWARDED_PROTO' => 'HTTPS']],
            'empty forwarded protocol' => [[], ['HTTP_X_FORWARDED_PROTO' => '']],
        ];
    }

    public function test_a_spoofed_forwarded_host_cannot_replace_the_pinned_actual_host(): void
    {
        $this->signedStatus(['HTTP_HOST' => 'attacker.onrender.com', 'HTTP_X_FORWARDED_HOST' => self::HOST])->assertForbidden();
        $this->signedStatus(['HTTP_X_FORWARDED_HOST' => 'attacker.example.test'])->assertOk();
    }

    public function test_valid_proxy_metadata_does_not_bypass_a_bad_hmac_signature(): void
    {
        $this->signedStatus(['HTTP_X_KPS_SIGNATURE' => str_repeat('0', 64)])->assertUnauthorized();
        $this->assertDatabaseCount('website_leads', 0);
    }

    public function test_forwarded_https_does_not_allow_a_signature_to_be_reused_on_a_different_action(): void
    {
        $this->call('POST', 'http://'.self::HOST.'/api/inbound/wordpress/consultations', [], [], [], $this->server(), '{}')->assertUnauthorized();
        $this->assertDatabaseCount('website_leads', 0);
    }

    public function test_native_https_remains_valid_with_proxy_opt_in_disabled(): void
    {
        config(['website_leads.trust_render_proxy' => false]);
        $this->signedStatus(['HTTPS' => 'on', 'SERVER_PORT' => 443, 'REMOTE_ADDR' => '203.0.113.25', 'HTTP_X_FORWARDED_PROTO' => ''])->assertOk();
    }

    public function test_temporary_trust_is_proto_only_and_the_original_state_is_restored_after_response(): void
    {
        $originalProxies = ['192.0.2.10'];
        $originalHeaders = Request::HEADER_X_FORWARDED_FOR;
        Request::setTrustedProxies($originalProxies, $originalHeaders);
        $request = Request::create('/api/inbound/wordpress/status', 'POST', [], [], [], $this->server([
            'HTTP_X_FORWARDED_HOST' => 'attacker.example.test', 'HTTP_X_FORWARDED_FOR' => '198.51.100.50',
        ]), '{}');
        $response = app(AuthenticateWordPressLead::class)->handle($request, function (Request $trusted): Response {
            $this->assertTrue($trusted->isSecure());
            $this->assertSame(self::HOST, $trusted->getHost());
            $this->assertSame('10.20.12.34', $trusted->getClientIp());
            $this->assertSame(['10.20.12.34'], Request::getTrustedProxies());
            $this->assertSame(Request::HEADER_X_FORWARDED_PROTO, Request::getTrustedHeaderSet());

            return new Response('ok');
        });
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($originalProxies, Request::getTrustedProxies());
        $this->assertSame($originalHeaders, Request::getTrustedHeaderSet());
    }

    public function test_original_trust_state_is_restored_when_the_downstream_action_throws(): void
    {
        $originalProxies = ['192.0.2.10'];
        $originalHeaders = Request::HEADER_X_FORWARDED_FOR;
        Request::setTrustedProxies($originalProxies, $originalHeaders);
        $request = Request::create('/api/inbound/wordpress/status', 'POST', [], [], [], $this->server(), '{}');
        try {
            app(AuthenticateWordPressLead::class)->handle($request, function (): Response {
                $this->assertSame(Request::HEADER_X_FORWARDED_PROTO, Request::getTrustedHeaderSet());
                throw new RuntimeException('Synthetic downstream exception');
            });
            $this->fail('Expected the synthetic downstream exception.');
        } catch (RuntimeException $error) {
            $this->assertSame('Synthetic downstream exception', $error->getMessage());
        }
        $this->assertSame($originalProxies, Request::getTrustedProxies());
        $this->assertSame($originalHeaders, Request::getTrustedHeaderSet());
    }

    public function test_proxy_opt_in_does_not_apply_outside_the_inbound_wordpress_path(): void
    {
        $request = Request::create('/api/auth/login', 'POST', [], [], [], $this->server(), '{}');
        try {
            app(AuthenticateWordPressLead::class)->handle($request, fn (): Response => new Response('unexpected'));
            $this->fail('A different path must not gain forwarded HTTPS trust.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame([], Request::getTrustedProxies());
        $this->assertSame(0, Request::getTrustedHeaderSet());
    }
}
