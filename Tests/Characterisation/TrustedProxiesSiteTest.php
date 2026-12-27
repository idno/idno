<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Core\Idno;
use Tests\Support\PrivateSiteTestCase;

/**
 * Who is believed when a request says it was made over https: a site that names no trusted proxies believes
 * `X-Forwarded-Proto` from anyone (so a site behind a proxy that has never heard of the setting keeps its
 * secure session cookie), and a site that names them believes it from those proxies alone. The site's own
 * address is https, as a site behind a TLS terminator has it; the requests arrive over plain http from 127.0.0.1.
 */
final class TrustedProxiesSiteTest extends PrivateSiteTestCase
{
    /** Gives the test's site an https address, as a site behind a TLS terminator has. */
    protected function configuredScheme(): string
    {
        return 'https';
    }

    /**
     * The session cookie the login page sets, asked of the test's own server (no setting) or of one with the given
     * trusted proxies.
     *
     * @param array<string, string> $headers The headers to send with the request, such as `X-Forwarded-Proto`.
     */
    private function loginPageCookie(string $trustedProxies, array $headers): string
    {
        $client = $trustedProxies === '' ? $this->site() : new HttpSiteClient($this->startExtraServer(['IDNO_TRUSTED_PROXIES' => $trustedProxies]));
        $header = (string) $client->request('GET', 'session/login', $headers)->header('Set-Cookie');
        $name = (string) Idno::site()->config()->sessionname;
        $start = strpos($header, $name . '=');
        $this->assertNotFalse($start, 'a session cookie in: ' . $header);

        return substr($header, (int) $start);
    }

    public function testWithoutTheSettingAForwardedHttpsRequestIsSecureAsBefore(): void
    {
        // Catches: an upgraded site behind a proxy that sets nothing losing its Secure session cookie.
        $this->assertMatchesRegularExpression('/;\s*secure\b/i', $this->loginPageCookie('', ['X-Forwarded-Proto' => 'https']));
    }

    public function testWithTheSettingAForwardedHeaderFromAStrangerIsIgnored(): void
    {
        // Catches: a visitor claiming https for a plain-http request and getting a Secure cookie (and an API key over http).
        $this->assertDoesNotMatchRegularExpression('/;\s*secure\b/i', $this->loginPageCookie('192.0.2.1', ['X-Forwarded-Proto' => 'https']));
    }

    public function testWithTheSettingTheTrustedProxyIsBelieved(): void
    {
        // Catches: naming the proxy switching https detection off for the requests it forwards.
        $this->assertMatchesRegularExpression('/;\s*secure\b/i', $this->loginPageCookie('127.0.0.1', ['X-Forwarded-Proto' => 'https']));
    }

    public function testABadSettingStopsTheSiteWithAMessageNamingIt(): void
    {
        // Catches: a mistyped proxy list being ignored, which would leave the site believing nobody (or everybody) in silence.
        [$exit, , $stderr] = $this->consoleWith(['IDNO_TRUSTED_PROXIES' => '10.0.0.0/0'], 'list');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('trusted_proxies', $stderr);
    }

    public function testABadSettingIsAServerErrorOverHttpAndNeverASiteThatTrustsNobodyInSilence(): void
    {
        // Catches: the boot swallowing the refusal, so a web site with a mistyped proxy list serves pages anyway.
        $response = (new HttpSiteClient($this->startExtraServer(['IDNO_TRUSTED_PROXIES' => '10.0.0.0/0'])))->request('GET', 'session/login');

        $this->assertSame(500, $response->status);
        $this->assertNotSame('', trim($response->body), 'an error page is drawn: an empty body would pass the checks below');
        // The message naming the entry is for the log and the console: a visitor learns nothing of the setting, a server path or a trace.
        foreach (['trusted_proxies', '10.0.0.0', '/Idno/', '.php', 'Stack trace', '#0 '] as $leak) {
            $this->assertStringNotContainsString($leak, $response->body, $leak);
        }
    }
}
