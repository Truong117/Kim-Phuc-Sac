<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateWordPressLead
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isTrustedRenderIngress($request)) {
            return $this->authenticate($request, $next);
        }
        $previousProxies = Request::getTrustedProxies();
        $previousHeaders = Request::getTrustedHeaderSet();
        // Render terminates HTTPS before the HTTP-only Caddy listener. Trust only
        // the verified hop's scheme, not forwarded host, port, path or client IP.
        Request::setTrustedProxies([(string) $request->server->get('REMOTE_ADDR')], Request::HEADER_X_FORWARDED_PROTO);
        try {
            return $this->authenticate($request, $next);
        } finally {
            // FrankenPHP can serve more requests in this process; keep this trust route-local.
            Request::setTrustedProxies($previousProxies, $previousHeaders);
        }
    }

    private function isTrustedRenderIngress(Request $request): bool
    {
        $host = mb_strtolower(trim((string) config('website_leads.render_host')));
        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        $proxies = config('website_leads.trusted_proxies', []);
        if (! config('website_leads.trust_render_proxy') || ! str_starts_with($request->getPathInfo(), '/api/inbound/wordpress/')
            || ! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.onrender\.com$/D', $host)
            || $request->getHost() !== $host || $request->header('X-Forwarded-Proto') !== 'https'
            || ! filter_var($remote, FILTER_VALIDATE_IP) || ! is_array($proxies) || $proxies === []) {
            return false;
        }
        foreach ($proxies as $proxy) {
            $parts = is_string($proxy) ? explode('/', $proxy) : [];
            if (count($parts) < 1 || count($parts) > 2 || ! filter_var($parts[0], FILTER_VALIDATE_IP)) {
                return false;
            }
            if (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] < 1
                || (int) $parts[1] > (str_contains($parts[0], ':') ? 128 : 32))) {
                return false;
            }
        }

        return IpUtils::checkIp($remote, $proxies);
    }

    private function authenticate(Request $request, Closure $next): Response
    {
        abort_unless(config('website_leads.enabled') && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes'), 503, 'WEBSITE_LEADS_DISABLED');
        abort_unless(app()->environment(['local', 'testing']) || $request->isSecure(), 403, 'HTTPS_REQUIRED');
        $secret = (string) config('website_leads.secret');
        $keyId = (string) config('website_leads.key_id');
        $source = (string) config('website_leads.source');
        abort_unless(strlen($secret) >= 32 && $keyId !== '' && preg_match('/^[a-z0-9_-]{3,80}$/D', $source), 503, 'WEBSITE_LEADS_NOT_CONFIGURED');
        // Global environment safety runs at boot; also match explicit markers here.
        $expected = match (app()->environment()) {
            'production' => 'production', 'staging' => 'staging', 'testing' => 'testing', default => 'development'
        };
        abort_unless(config('environment_safety.database_environment') === $expected, 503, 'WEBSITE_LEADS_ENVIRONMENT_MISMATCH');
        abort_unless(strlen($request->getContent()) <= 32768 && $request->getQueryString() === null, 413, 'INVALID_INTEGRATION_REQUEST');
        abort_unless($request->isJson(), 415, 'JSON_REQUIRED');
        $timestamp = (string) $request->header('X-KPS-Timestamp', '');
        $signature = (string) $request->header('X-KPS-Signature', '');
        abort_unless(ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= 300
            && hash_equals($keyId, (string) $request->header('X-KPS-Key-Id', '')) && preg_match('/^[a-f0-9]{64}$/D', $signature), 401, 'INVALID_INTEGRATION_SIGNATURE');
        $canonical = $timestamp."\n".$request->method()."\n".$request->getPathInfo()."\n".hash('sha256', $request->getContent());
        abort_unless(hash_equals(hash_hmac('sha256', $canonical, $secret), $signature), 401, 'INVALID_INTEGRATION_SIGNATURE');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
