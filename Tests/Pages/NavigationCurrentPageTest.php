<?php

namespace Tests\Pages {

    use Idno\Core\Idno;
    use Idno\Core\Webservice;

    /**
     * The side navigation tells a screen reader which item is the page being served (aria-current), once, and not on a page that is
     * none of them. The page is chosen on the server, not from the address.
     */
    class NavigationCurrentPageTest extends \Tests\IdnoTestCase
    {
        /** Fetches a page of the site and returns the labels of the navigation items marked `aria-current="page"`. */
        private function currentItems(string $path): array
        {
            $result = Webservice::get(rtrim(Idno::site()->config()->getDisplayURL(), '/') . $path);
            $html = (string) $result['content'];
            preg_match_all('#<(?:a|button)\b[^>]*aria-current="page"[^>]*>(.*?)</(?:a|button)>#s', $html, $found);

            return array_map(static fn ($label) => trim(preg_replace('/\s+/', ' ', strip_tags($label))), $found[1]);
        }

        public function testTheLoginPageMarksLogIn()
        {
            $this->assertSame(['Sign in'], $this->currentItems('/session/login'), 'If this is failing, you may need to set IDNO_DOMAIN.');
        }

        public function testAPageThatIsNoItemAndAMissingPageMarkNothing()
        {
            $this->assertSame([], $this->currentItems('/no-such-page-' . substr(md5((string) rand()), 0, 8)));
        }
    }
}
