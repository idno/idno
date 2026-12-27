<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\PageHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Fixtures\ClaimingPage;
use Tests\Fixtures\LegacyPlainPage;

/**
 * The route table's choice for a request (`PageHandler::choiceFor()`, over `toroPath()`): the class, the pattern and the arguments the old router's own
 * lookup gives, which the routed pages (a post's permalink, a profile) and the Legacy pages plugin are served by. A wrong choice serves the wrong page at an
 * address, or a page at an address it was never registered for.
 */
final class PageHandlerChoiceTest extends TestCase
{
    /**
     * Builds a request with the given server variables.
     *
     * @param array $server The server variables, such as REQUEST_URI and REQUEST_METHOD
     */
    private function request(array $server): Request
    {
        return new Request([], [], [], [], [], $server);
    }

    /**
     * The table's choice for a request to the address, with the given method.
     *
     * @return array{}|array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string} The chosen class, pattern, arguments and path; empty when no route takes the request
     */
    private function choice(PageHandler $routes, string $uri, string $method = 'GET'): array
    {
        return PageHandler::choiceFor($routes, $this->request(['REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method]));
    }

    public function testNothingRegisteredChoosesNothing(): void
    {
        $this->assertSame([], $this->choice(new PageHandler(), '/_test/claimable'));
    }

    /** Catches: a page registered with an optional trailing slash that is not found with one, or with the one leading slash Toro allows. */
    public function testARegisteredPatternIsChosenWithOrWithoutTheSlashes(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', LegacyPlainPage::class);

        foreach (['/_test/claimable', '/_test/claimable/', '//_test/claimable', '//_test/claimable/'] as $path) {
            $this->assertSame(LegacyPlainPage::class, $this->choice($routes, $path)['class'] ?? null, $path);
        }
        $this->assertSame([], $this->choice($routes, '/_test/claimable/more'));
        $this->assertSame([], $this->choice($routes, '///_test/claimable'), 'as Toro: one leading slash is optional');
    }

    public function testAHandlerIsNamedWithoutALeadingBackslash(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', '\\' . LegacyPlainPage::class);

        $this->assertSame(LegacyPlainPage::class, $this->choice($routes, '/_test/claimable')['class'] ?? null);
    }

    /** Catches: a plugin's hijackRoute() that does not come before the patterns registered earlier. */
    public function testAHijackComesFirst(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', LegacyPlainPage::class);
        $routes->addRoute('/_test/(.*)', LegacyPlainPage::class);
        $routes->hijackRoute('/_test/(?:claimable|other)/?', ClaimingPage::class);

        $this->assertSame(ClaimingPage::class, $this->choice($routes, '/_test/claimable')['class'] ?? null);
        $this->assertSame(ClaimingPage::class, $this->choice($routes, '/_test/other')['class'] ?? null);
        $this->assertSame(LegacyPlainPage::class, $this->choice($routes, '/_test/third')['class'] ?? null);
    }

    /** Catches: an identical pattern registered later that does not replace the earlier handler in its place. */
    public function testAnIdenticalPatternRegisteredLaterIsChosen(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', LegacyPlainPage::class);
        $routes->addRoute('/_test/(claimable|other)/?', LegacyPlainPage::class);
        $routes->addRoute('/_test/claimable/?', ClaimingPage::class);

        $this->assertSame(ClaimingPage::class, $this->choice($routes, '/_test/claimable')['class'] ?? null, 'the same key keeps its place and takes the later class');
    }

    /** Catches: a broader pattern registered later that wins over the first one that matches. */
    public function testADifferentMatchingPatternRegisteredLaterIsNotChosen(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', LegacyPlainPage::class);
        $routes->addRoute('/_test/(claimable|other)/?', ClaimingPage::class);

        $this->assertSame(LegacyPlainPage::class, $this->choice($routes, '/_test/claimable')['class'] ?? null, 'the first registered pattern that matches wins');
    }

    public function testAnExactKeyIsCheckedFirst(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/(.*)', LegacyPlainPage::class);
        $routes->addRoute('/_test/claimable', ClaimingPage::class);

        $this->assertSame(ClaimingPage::class, $this->choice($routes, '/_test/claimable')['class'] ?? null, 'the exact key before any pattern, as Toro');
        $this->assertSame(LegacyPlainPage::class, $this->choice($routes, '/_test/claimable/')['class'] ?? null);
    }

    /** Catches: a permalink or profile served with the wrong argument (the slug, the handle): the captured groups, in order, are the arguments. */
    public function testTheArgumentsAreTheCapturedGroupsAndTheTokensStandForTheirExpressions(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/entry/:id/?', LegacyPlainPage::class);
        $routes->addRoute('/:string/:number', ClaimingPage::class);

        $this->assertSame(['class' => LegacyPlainPage::class, 'arguments' => ['abc-1']], array_intersect_key($this->choice($routes, '/entry/abc-1'), ['class' => 0, 'arguments' => 0]));
        $this->assertSame(['abc', '12'], $this->choice($routes, '/abc/12')['arguments'] ?? null);
        $this->assertSame([], $this->choice($routes, '/abc/de'), ':number is digits');
    }

    /** Catches: a lookup that is made again for every listener that asks, or that answers a request for another method or path with the first one's choice. */
    public function testTheChoiceIsMadeOncePerRequestAndNotReusedForAnotherPath(): void
    {
        $routes = new PageHandler();
        $routes->addRoute('/_test/claimable/?', LegacyPlainPage::class);
        $request = $this->request(['REQUEST_URI' => '/_test/claimable', 'REQUEST_METHOD' => 'GET']);

        $first = PageHandler::choiceFor($routes, $request);
        $this->assertSame($first, PageHandler::recordedChoice($routes, $request));
        $request->server->set('REQUEST_URI', '/_test/other');
        $this->assertNull(PageHandler::recordedChoice($routes, $request), 'the recorded choice is not the other path\'s');
        $this->assertSame([], PageHandler::choiceFor($routes, $request));
    }

    /** Catches: a page found by a path other than the one the old router itself is given (and so served at an address the router would not serve it at). */
    public function testToroPathPrefersPathInfo(): void
    {
        $this->assertSame('/from-path-info', PageHandler::toroPath($this->request(['PATH_INFO' => '/from-path-info', 'ORIG_PATH_INFO' => '/orig', 'REQUEST_URI' => '/uri?x=1'])));
        $this->assertSame('/orig', PageHandler::toroPath($this->request(['ORIG_PATH_INFO' => '/orig', 'REQUEST_URI' => '/uri?x=1'])));
        $this->assertSame('/uri', PageHandler::toroPath($this->request(['ORIG_PATH_INFO' => '/index.php', 'REQUEST_URI' => '/uri?x=1'])), '/index.php is no path');
        $this->assertSame('/uri', PageHandler::toroPath($this->request(['REQUEST_URI' => '/uri?x=1'])));
        $this->assertSame('//uri/', PageHandler::toroPath($this->request(['REQUEST_URI' => '//uri/'])), 'as given');
        $this->assertSame('/uri%FF', PageHandler::toroPath($this->request(['REQUEST_URI' => '/uri%FF?a'])), 'undecoded');
        $this->assertSame('/', PageHandler::toroPath($this->request([])));
        $this->assertSame('?x=1', PageHandler::toroPath($this->request(['REQUEST_URI' => '?x=1'])), 'Toro cuts at a question mark only after the first byte');
    }

    public function testToroPathIsThePathToroServes(): void
    {
        $this->assertSame('/entry/abc', PageHandler::toroPath($this->request(['REQUEST_URI' => '/entry/abc?_t=json', 'REQUEST_METHOD' => 'GET'])));
    }
}
