<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use IdnoPlugins\IndiePub\Service\Micropub;
use Symfony\Component\HttpFoundation\Request;
use Tests\IdnoTestCase;

/**
 * What a listener of the Micropub events is given.
 */
final class MicropubListenersTest extends IdnoTestCase
{
    // A listener written for 1.x reads the request with the page's `getInput()` and `uploads()`: given anything else, it fails with an undefined method
    // (after the post is saved, for the success event: the client sees an error and posts it again)
    public function testAListenerOfTheStartEventGetsAPageItCanReadTheRequestFrom(): void
    {
        $context = new PageContext(Request::create('/micropub/endpoint', 'POST', ['content' => 'Hello']), new SitePage('IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', methods: ['POST']));
        $site = Idno::site();
        $context->setLegacyPage(new \Idno\Legacy\ControllerPage($context));
        $seen = [];
        $listener = function ($event) use (&$seen): void {
            $page = $event->data()['page'] ?? null;
            $seen = [$page instanceof \Idno\Common\Page, $page instanceof \Idno\Common\Page ? $page->getInput('content') : null, $page instanceof \Idno\Common\Page ? $page->uploads('photo') : null];
        };
        $site->events()->addListener('indiepub/post/start', $listener);
        try {
            Idno::container()->get(Micropub::class)->started($context);
        } finally {
            $site->events()->removeListener('indiepub/post/start', $listener);
        }

        $this->assertSame([true, 'Hello', []], $seen);
    }
}
