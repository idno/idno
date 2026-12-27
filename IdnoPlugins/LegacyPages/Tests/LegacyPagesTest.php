<?php

declare(strict_types=1);

namespace IdnoPlugins\LegacyPages\Tests;

use Tests\Characterisation\HttpSiteClient;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A 1.x plugin's page (an `Idno\Common\Page` class registered in the route table) on a site with the Legacy pages plugin on, over HTTP: it is served as
 * Idno 1.x served it, with the same form token, private-site and error handling. The pages are the test fixtures `TestEventHooks` registers:
 * `/_test/legacy-plain` (LegacyPlainPage, `?throw=1` makes it fail) and `/_test/legacy-claim` (ClaimingPage, which answers `claimed`, `claimed-post`, ...).
 */
final class LegacyPagesTest extends PrivateSiteTestCase
{
    use LogsIn;

    /** Turns the Legacy pages plugin on in the test site. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("LegacyPages");'));
    }

    /** Catches: a site that kept a 1.x plugin, with Legacy pages on, finding the plugin's pages answer "page not found". */
    public function testAPluginsLegacyPageIsServed(): void
    {
        $response = $this->site()->request('GET', '_test/legacy-plain');

        $this->assertSame(200, $response->status, $this->serverLog());
        $this->assertSame("plain\n", $response->body);
        $this->assertStringStartsWith('text/plain', (string) $response->header('Content-Type'));
    }

    /**
     * Catches: a legacy page acting on a POST another site made a visitor's browser send (no form token), and a legacy page's own form failing once it
     * carries the token.
     */
    public function testAPostIsActedOnOnlyWithTheFormToken(): void
    {
        $login = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($login);
        $headers = ['Cookie' => $cookie];

        $refused = $this->site()->request('POST', '_test/legacy-claim', $headers, ['anything' => '1']);
        $this->assertNotSame('claimed-post', $refused->body, 'no token: the page does not act');

        $taken = $this->site()->request('POST', '_test/legacy-claim', $headers, self::formToken($login->body, 'session/login') + ['anything' => '1']);
        $this->assertSame('claimed-post', $taken->body, $this->serverLog());
    }

    /**
     * Catches: a single sign-on plugin that replaced the login page with `hijackRoute('/session/login', ...)` finding the password form back, in every
     * spelling of the address.
     */
    public function testALegacyPageAPluginPutAtTheLoginAddressTakesIt(): void
    {
        $client = new HttpSiteClient($this->startExtraServer(['IDNO_TEST_CLAIM_ROUTES' => 'login-hijack']));

        foreach (['session/login', 'session/login/'] as $path) {
            $response = $client->request('GET', $path);
            $this->assertSame(200, $response->status, $path);
            $this->assertSame('claimed', $response->body, $path);
        }
    }

    /**
     * Catches: a 1.x plugin with a catch-all pattern (`/(.*)`, `/:id/?`) taking the login page, the profile form or any other address a page of the site
     * serves, in any method or spelling, once Legacy pages is on; the pattern still serves the addresses nothing else does.
     */
    public function testABroadPatternTakesNoAddressAControllerServes(): void
    {
        $client = new HttpSiteClient($this->startExtraServer(['IDNO_TEST_CLAIM_ROUTES' => 'broad']));

        foreach ([['GET', 'session/login'], ['GET', 'session/login/'], ['GET', 'session//login'], ['DELETE', 'session/login'], ['PUT', 'account/settings/'], ['GET', 'search/']] as [$method, $path]) {
            $response = $client->request($method, $path);
            $this->assertNotSame('claimed', $response->body, "$method $path");
            $this->assertStringNotContainsString('claimed-', $response->body, "$method $path");
        }
        $this->assertSame('claimed', $client->request('GET', '_test/no-page-here')->body, 'an address no controller serves');
        $this->assertSame('claimed', $client->request('GET', 'abc')->body, 'an address no controller serves');
    }

    /** Catches: a private site showing a plugin's page to a visitor who is not signed in. */
    public function testAPrivateSiteDoesNotShowALegacyPageToASignedOutVisitor(): void
    {
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->walled_garden = true; $config->save(); return true;');

        $response = $this->site()->request('GET', '_test/legacy-plain');

        $this->assertNotSame("plain\n", $response->body, 'the page did not run');
        $this->assertContains($response->status, [302, 403], 'the visitor is sent to log in or refused: ' . $response->status);
    }

    /** Catches: a plugin's page that fails giving a blank answer or a page that is not the site's, where 1.x showed its error page. */
    public function testALegacyPageThatFailsIsTheLegacyErrorPage(): void
    {
        $response = $this->site()->request('GET', '_test/legacy-plain?throw=1');

        $this->assertSame(500, $response->status);
        $this->assertStringStartsWith('text/html', (string) $response->header('Content-Type'));
        $this->assertStringContainsString('the legacy page broke', $response->body);
    }
}
