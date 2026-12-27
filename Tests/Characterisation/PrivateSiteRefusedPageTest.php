<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The page a visitor of a private site is refused with: it has a title in the browser's tab, and it does not advertise feeds, a webmention endpoint,
 * Micropub or IndieAuth that the visitor cannot use. A member who is signed in still finds them.
 */
final class PrivateSiteRefusedPageTest extends PrivateSiteTestCase
{
    use LogsIn;

    /** The environment that makes the site private (walled garden). */
    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    /**
     * Catches a private site's front door that has a blank tab title and advertises endpoints (in its head and in webmention `Link` headers) to someone
     * who is turned away.
     */
    public function testTheRefusedPageHasATitleAndAdvertisesNothingTheVisitorCannotUse(): void
    {
        $member = $this->registerUser('ada');
        $title = (string) $this->runInSite('return \Idno\Core\Idno::site()->config()->getTitle();');

        $visitor = $this->site()->request('GET', '/');
        $this->assertSame(403, $visitor->status);
        $this->assertSame(1, preg_match('#<title[^>]*>(.*?)</title>#s', $visitor->body, $found));
        $this->assertNotSame('', trim(html_entity_decode($found[1])), 'the tab has a title');
        $this->assertStringContainsString(htmlspecialchars($title, ENT_QUOTES), $found[1]);
        foreach (['webmention', 'micropub', 'authorization_endpoint', 'token_endpoint', 'alternate'] as $rel) {
            $this->assertStringNotContainsString('rel="' . $rel . '"', $visitor->body, $rel . ' is not advertised in the head');
        }
        $this->assertSame([], preg_grep('/webmention/i', $visitor->lines('Link')), 'nor in a Link header');

        $signedIn = $this->site()->request('GET', '/content/all', ['Cookie' => $member]);
        $this->assertSame(200, $signedIn->status);
        $this->assertStringContainsString('rel="webmention"', $signedIn->body, 'a signed-in member\'s pages still advertise them');
        $this->assertNotSame([], preg_grep('/webmention/i', $signedIn->lines('Link')));
    }
}
