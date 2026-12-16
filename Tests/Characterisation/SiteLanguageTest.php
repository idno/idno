<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Translation\CatalogueLoader;
use Idno\Translation\SiteLanguages;
use Tests\Support\PrivateSiteTestCase;

/**
 * The language of the site as an administrator sets it (the language field of the site settings), and what it governs: the pages whatever the browser
 * asks, the `<html lang>` of a page and the `<language>` of a feed. Each test runs on a site of its own.
 */
final class SiteLanguageTest extends PrivateSiteTestCase
{
    /** A heading of the sign-in page, whose translation each test reads from the catalogue it is about. */
    private const HEADING = 'Welcome back!';

    /** @param array<string, mixed> $settings */
    private function storeSettings(array $settings): void
    {
        $this->runInSite(
            '$config = \Idno\Core\Idno::site()->config();' . "\n"
            . 'foreach (json_decode(' . $this->literal(json_encode($settings, JSON_THROW_ON_ERROR)) . ', true) as $key => $value) { $config->config[$key] = $value; }' . "\n"
            . '$config->save(); return true;'
        );
    }

    /** What the site has stored as its language: null when it has none. */
    private function storedLanguage(): ?string
    {
        $stored = $this->runInSite('$record = \Idno\Core\Idno::site()->db()->getAnyRecord("config"); return $record["language"] ?? null;');

        return is_string($stored) ? $stored : null;
    }

    private function translation(string $locale, string $text): string
    {
        $translated = (new CatalogueLoader())->load(dirname(__DIR__, 2) . '/languages', 'idno', $locale)[$text] ?? '';
        $this->assertNotSame('', $translated, $locale . ' translates ' . $text);

        return htmlspecialchars($translated, ENT_QUOTES);
    }

    /**
     * Catches: a Swahili site showing English to the browsers that ask for English, or the reverse.
     */
    public function testWithASiteLanguageThePageIsInItWhateverTheBrowserAsks(): void
    {
        $this->registerUser('alice');
        $this->storeSettings(['language' => 'sw_KE']);

        foreach (['en', 'fr-FR,fr;q=0.9'] as $asked) {
            $page = $this->site()->request('GET', 'session/login', ['Accept-Language' => $asked]);

            $this->assertSame(200, $page->status, $this->serverLog());
            $this->assertStringContainsString('<html lang="sw-KE"', $page->body, $asked);
            $this->assertStringContainsString($this->translation('sw_KE', self::HEADING), $page->body, $asked);
        }

        // feed readers are told the site's language too, not English
        $feed = $this->site()->request('GET', 'feed.xml', ['Accept-Language' => 'en']);
        $this->assertSame(200, $feed->status, $this->serverLog());
        $this->assertStringContainsString('<language>sw-KE</language>', $feed->body);
    }

    /**
     * Catches: existing sites, which chose no language, changing behaviour: the browser still decides.
     */
    public function testWithoutASiteLanguageTheBrowserStillChooses(): void
    {
        $this->registerUser('alice');

        $french = $this->site()->request('GET', 'session/login', ['Accept-Language' => 'fr-FR,fr;q=0.9']);
        $this->assertStringContainsString('<html lang="fr-FR"', $french->body);
        $this->assertStringContainsString($this->translation('fr_FR', self::HEADING), $french->body);

        $english = $this->site()->request('GET', 'session/login', ['Accept-Language' => 'en']);
        $this->assertStringContainsString('<html lang="en"', $english->body);

        $none = $this->site()->request('GET', 'session/login');
        $this->assertStringContainsString('<html lang="en"', $none->body);
    }

    /**
     * Catches: a cache in front of the site keeping one visitor's page and giving it to a visitor whose browser asks for another language; and a site
     * that fixed its language being told to cache by the browser's header, which does not decide anything there.
     */
    public function testThePageVariesByTheBrowsersLanguageOnlyWhenTheBrowserChoosesIt(): void
    {
        $this->registerUser('alice');

        $browser = $this->site()->request('GET', 'session/login', ['Accept-Language' => 'fr-FR,fr;q=0.9']);
        $this->assertStringContainsStringIgnoringCase('accept-language', (string) $browser->header('Vary'));

        $this->storeSettings(['language' => 'sw_KE']);
        $pinned = $this->site()->request('GET', 'session/login', ['Accept-Language' => 'fr-FR,fr;q=0.9']);
        $this->assertStringNotContainsStringIgnoringCase('accept-language', (string) $pinned->header('Vary'));
    }

    /**
     * Catches: every request for an address that names no content type reading all nine languages' catalogues again, because the map of names is
     * never kept in the cache pool (or is kept under a key that changes with each request).
     */
    public function testTheMapOfTypeNamesInEveryLanguageIsKeptInThePoolAfterTheFirstMiss(): void
    {
        $this->assertSame([], $this->runInSite('return \Idno\Common\ContentType::categoryTitleToClasses("nothing-has-this-name");'));

        $kept = 'return [\Idno\Common\ContentType::namesCacheKey(), \Idno\Core\Idno::site()->cache()->load(\Idno\Common\ContentType::namesCacheKey()) !== null];';
        [$key, $isKept] = $this->runInSite($kept);
        $this->assertTrue($isKept, 'the first miss stored the map, for the next request to read');
        $this->assertSame($key, $this->runInSite($kept)[0], 'the key does not change from one request to the next');
    }

    /**
     * Catches: a language field that does nothing (not stored, or stored and not used by the next page), or one that leaves the other settings unsaved.
     */
    public function testTheAdministratorSetsTheSiteLanguage(): void
    {
        $cookie = $this->registerUser('alice');
        $form = $this->site()->request('GET', 'admin/', ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status, $this->serverLog());
        $this->assertMatchesRegularExpression('/<select[^>]*name="language"/', $form->body, 'the form has the field');
        foreach (SiteLanguages::LOCALES as $locale => $name) {
            $this->assertMatchesRegularExpression('/<option[^>]*value="' . $locale . '"[^>]*lang="' . str_replace('_', '-', $locale) . '"/', $form->body, $locale . ' is offered, with its own tag');
        }

        $post = $this->site()->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($form->body, 'admin/') + ['title' => 'A Swahili Site', 'language' => 'sw_KE']);

        $this->assertSame(302, $post->status, $this->serverLog());
        $this->assertSame('sw_KE', $this->storedLanguage());
        $next = $this->site()->request('GET', 'admin/', ['Cookie' => $cookie, 'Accept-Language' => 'en']);
        $this->assertStringContainsString('<html lang="sw-KE"', $next->body);
        $this->assertMatchesRegularExpression('/<option[^>]*value="sw_KE"[^>]*selected/', $next->body, 'the field shows what is stored');
        $unreviewed = array_map(static fn ($language) => $language->name, array_filter((new SiteLanguages(dirname(__DIR__, 2)))->offered(), static fn ($language) => !$language->reviewed));
        $this->assertNotSame([], $unreviewed);
        $this->assertMatchesRegularExpression('/id="language-review"[^>]*>([^<]*)</', $next->body, 'the page says which translations nobody has checked yet');
        preg_match('/id="language-review"[^>]*>([^<]*)</', $next->body, $review);
        foreach ($unreviewed as $name) {
            $this->assertStringContainsString(htmlspecialchars($name, ENT_QUOTES), $review[1], $name);
        }

        $cleared = $this->site()->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($next->body, 'admin/') + ['language' => '']);
        $this->assertSame(302, $cleared->status);
        $this->assertContains($this->storedLanguage(), [null, ''], 'the first option leaves each visitor to their browser');
    }

    /**
     * Catches: a language nobody ships (or a made-up one that builds a path) being stored from a hand-made request, and a refused field losing the rest of the form.
     */
    public function testALanguageThatIsNotOfferedIsRefused(): void
    {
        $cookie = $this->registerUser('alice');
        $this->storeSettings(['language' => 'de_DE']);
        $form = $this->site()->request('GET', 'admin/', ['Cookie' => $cookie]);

        foreach (['xx_YY', ['sw_KE']] as $bad) { // the other values are in AdminPagesTest
            $post = $this->site()->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($form->body, 'admin/') + ['title' => 'Saved Anyway', 'language' => $bad]);

            $this->assertSame(302, $post->status, $this->serverLog());
            $this->assertSame('de_DE', $this->storedLanguage(), 'the language is as it was: ' . json_encode($bad));
            $next = $this->site()->request('GET', 'admin/', ['Cookie' => $cookie]);
            $this->assertStringContainsString('class="idno-message"', $next->body, 'the administrator is told');
            $this->assertStringContainsString('value="Saved Anyway"', $next->body, 'the other fields are saved');
            $this->storeSettings(['title' => 'Before']);
        }
    }

    /**
     * Catches: a site whose stored language is one the form does not offer (set by hand in config.ini once, then stored) silently going back to "each
     * visitor's own language" the next time the administrator saves anything.
     */
    public function testSavingTheTitleKeepsAStoredLanguageTheFormDoesNotOffer(): void
    {
        $cookie = $this->registerUser('alice');
        $this->storeSettings(['language' => 'en_GB']);
        $form = $this->site()->request('GET', 'admin/', ['Cookie' => $cookie]);
        $this->assertMatchesRegularExpression('/<option[^>]*value="en_GB"[^>]*selected/', $form->body, 'the stored language is shown as chosen');

        $post = $this->site()->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($form->body, 'admin/') + ['title' => 'New Title', 'language' => 'en_GB']);

        $this->assertSame(302, $post->status, $this->serverLog());
        $this->assertSame('en_GB', $this->storedLanguage(), 'saving the title keeps the language');

        $other = $this->site()->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($form->body, 'admin/') + ['title' => 'New Title', 'language' => 'pt_BR']);
        $this->assertSame(302, $other->status, $this->serverLog());
        $this->assertSame('en_GB', $this->storedLanguage(), 'only the language already stored is accepted, no other that the form does not offer');
    }

    /**
     * Catches: a form that offers to change a language the site's configuration pins (the change would be stored and silently ignored).
     */
    public function testAConfiguredLanguageIsShownAndCannotBeChanged(): void
    {
        $cookie = $this->registerUser('alice');
        $url = $this->startExtraServer(['IDNO_LANGUAGE' => 'fr_FR']);
        $server = new HttpSiteClient($url);

        $form = $server->request('GET', 'admin/', ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status, $this->extraServerLog($url));
        $this->assertMatchesRegularExpression('/<select[^>]*name="language"[^>]*disabled|<select[^>]*disabled[^>]*name="language"/', $form->body, 'the field is disabled');
        $this->assertMatchesRegularExpression('/<option[^>]*value="fr_FR"[^>]*selected/', $form->body, 'it shows the configured language');
        $this->assertStringContainsString('id="language-fixed"', $form->body, 'and says the configuration sets it');
        $this->assertStringContainsString('config.ini', $form->body);

        $post = $server->request('POST', 'admin/', ['Cookie' => $cookie], $this->formToken($form->body, 'admin/') + ['title' => 'Still Saved', 'language' => 'de_DE']);

        $this->assertSame(302, $post->status, $this->extraServerLog($url));
        $this->assertNull($this->storedLanguage(), 'neither what the form sent nor the language the configuration sets is copied into the stored settings');
        $this->assertStringContainsString('value="Still Saved"', $server->request('GET', 'admin/', ['Cookie' => $cookie])->body, 'the rest of the form is saved');
    }
}
