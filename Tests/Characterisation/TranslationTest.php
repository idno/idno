<?php

namespace Tests\Characterisation {

    /**
     * The locale of a request is its Accept-Language header, and the page draws the string from the plugin's
     * catalogue (IdnoPlugins/Event ships a fr_FR one). Nothing here needs the gettext extension, and the
     * header is never used as a path. Idno 2026 shows the name of each content type (`Event`, from that catalogue) in the
     * compose dialog of a signed-in member, so the pages are the member's.
     */
    class TranslationTest extends CharacterisationTestCase
    {
        use \Tests\Support\LogsIn;

        private ?string $cookie = null;

        /**
         * The name of the Event content type as the plugin's own French catalogue has it, read at test time as the page prints it: the
         * test never spells a translation, so the catalogue can be corrected without it.
         */
        private static function eventInFrench(): string
        {
            $french = (new \Idno\Translation\CatalogueLoader())->load(dirname(__DIR__, 2) . '/IdnoPlugins/Event/languages', 'event', 'fr_FR')['Event'] ?? '';
            if ($french === '' || $french === 'Event') {
                self::fail('the Event plugin has no French name for itself to look for');
            }

            return htmlspecialchars($french, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        /** Requests the all-content page as a logged-in member, with the given Accept-Language header, or none when null. */
        private function page(?string $acceptLanguage): \Tests\Characterisation\SiteResponse
        {
            $this->cookie ??= $this->logIn($this->user()); // a site with a user serves its pages instead of the registration redirect
            $headers = $acceptLanguage === null ? [] : ['Accept-Language' => $acceptLanguage];

            return $this->site()->request('GET', 'content/all/', $headers + ['Cookie' => $this->cookie]);
        }

        public function testAFrenchRequestDrawsTheFrenchString(): void
        {
            $r = $this->page('fr-FR,fr;q=0.9,en;q=0.8');

            $this->assertSame(200, $r->status);
            $this->assertStringContainsString(self::eventInFrench(), $r->body);
        }

        public function testALanguageOnlyOrALowerCaseOrAnotherRegionFindsTheFrenchCatalogue(): void
        {
            foreach (['fr', 'fr-fr', 'FR-FR', 'fr-CA', 'fr-CA,fr;q=0.9'] as $header) {
                $r = $this->page($header);

                $this->assertSame(200, $r->status, $header);
                $this->assertStringContainsString(self::eventInFrench(), $r->body, $header);
            }
        }

        public function testARequestWithoutTheHeaderDrawsTheEnglishOne(): void
        {
            $r = $this->page(null);

            $this->assertSame(200, $r->status);
            $this->assertStringNotContainsString(self::eventInFrench(), $r->body);
            $this->assertStringContainsString('Event</div>', $r->body);
        }

        public function testALocaleThatIsNotOneIsTheDefault(): void
        {
            foreach (['../../etc', 'fr_FR/../../x', '*', str_repeat('fr-', 100)] as $header) {
                $r = $this->page($header);

                $this->assertSame(200, $r->status, $header);
                $this->assertStringNotContainsString(self::eventInFrench(), $r->body, $header);
            }
        }
    }
}
