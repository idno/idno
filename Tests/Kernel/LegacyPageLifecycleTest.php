<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Legacy\LegacyPageLifecycle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Fixtures\RecordingMailTransport;

/**
 * The page lifecycle's legacy adapter, in the process of the suite (the rig's site, a visitor, a public site): what it
 * answers for a page that is not an account page, and that reporting an exception logs it and never throws.
 * The lifecycle in order, around a real request, is `Tests\Characterisation\SitePageLifecycleTest`.
 */
final class LegacyPageLifecycleTest extends TestCase
{
    /** A page context for a request of the home page for the page. */
    private function context(SitePage $page): PageContext
    {
        return new PageContext(Request::create('/'), $page);
    }

    public function testAVisitorMayViewAPageOnAPublicSite(): void
    {
        $this->assertTrue(Idno::site()->config()->isPublicSite(), 'the rig\'s site is public');

        $this->assertTrue((new LegacyPageLifecycle())->mayView($this->context(new SitePage('Tests\Fixtures\SitePageFixture'))));
    }

    public function testNoRequestIsAnApiRequestHere(): void
    {
        $lifecycle = new LegacyPageLifecycle();

        $this->assertFalse($lifecycle->refusesApiRequest($this->context(new SitePage('Tests\Fixtures\SitePageFixture', accountPage: true))));
        $this->assertFalse($lifecycle->refusesApiRequest($this->context(new SitePage('Tests\Fixtures\SitePageFixture'))));
    }

    public function testThereAreNoStandardHeadersUnderUnitTestsAsThereWereNoneFromPageInit(): void
    {
        // The test bootstrap defines IDNO_UNIT_TEST; the three headers a request sends are asserted over HTTP.
        $this->assertTrue(defined('IDNO_UNIT_TEST'));
        $this->assertSame([], (new LegacyPageLifecycle())->standardHeaders());
    }

    public function testReportingAnExceptionLogsItAndNeverThrows(): void
    {
        $log = sys_get_temp_dir() . '/idno-lifecycle-' . bin2hex(random_bytes(6)) . '.log';
        $previous = ini_set('error_log', $log);
        RecordingMailTransport::drain();
        try {
            (new LegacyPageLifecycle())->reportException(new \RuntimeException('a page failed'));
            $lines = is_file($log) ? (string) file_get_contents($log) : '';
        } finally {
            ini_set('error_log', (string) $previous);
            if (is_file($log)) {
                unlink($log);
            }
            RecordingMailTransport::drain();
        }

        $this->assertStringContainsString('a page failed [', $lines);
        $this->assertStringContainsString(basename(__FILE__), $lines);
    }

    /** A page context for a request to the given method, for a page that takes GET and POST and is exempt from the form token. */
    private function exempt(string $method = 'POST'): PageContext
    {
        return new PageContext(Request::create('/', $method), new SitePage('Tests\Fixtures\SitePageFixture', methods: ['GET', 'POST'], formTokenReplacedBy: 'a test'));
    }

    public function testAnExemptPagesStateChangingRequestThatWasNotMadeStatelessIsNeverEntered(): void
    {
        $lifecycle = new LegacyPageLifecycle();
        $this->assertFalse(Idno::site()->session()->isAPIRequest());

        try {
            $lifecycle->enter($this->exempt());
            $this->fail('an exempt page was entered with the browser session\'s user still the request\'s');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('beginStatelessRequest', $e->getMessage());
        }
    }

    public function testTheTokenCheckDependsOnTheRequestBeingStatelessAndNeverOnTheAttribute(): void
    {
        $lifecycle = new LegacyPageLifecycle();
        $check = new \ReflectionMethod($lifecycle, 'requireFormToken');
        $page = new \Idno\Legacy\BarePage();
        $session = Idno::site()->session();
        $saved = $_SESSION ?? [];
        $uri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/';

        try {
            // (PUT is refused with no token whatever the page declared: the check does not read the attribute)
            try {
                $check->invoke($lifecycle, 'PUT', $page, \Symfony\Component\HttpFoundation\Request::create('/', 'PUT'));
                $this->fail('a request that is not stateless needs the token');
            } catch (AccessDeniedHttpException) {
                $this->addToAssertionCount(1);
            }
            // (the flag `beginStatelessRequest()` sets, set alone: the real call lets go of the process's session and its user, which no later test may find gone)
            $flag = new \ReflectionProperty($session, 'apiRequest');
            $flag->setValue($session, true);
            $check->invoke($lifecycle, 'PUT', $page, \Symfony\Component\HttpFoundation\Request::create('/', 'PUT'));
            $this->assertTrue($session->isAPIRequest());
        } finally {
            $session->resetStatelessAuthentication();
            $_SESSION = $saved;
            if ($uri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $uri;
            }
        }
    }
}
