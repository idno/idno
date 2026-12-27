<?php

declare(strict_types=1);

namespace Tests\Unit\Install;

use Idno\Install\AdministratorDetails;
use Idno\Install\InstallPage;
use Idno\Translation\CatalogueLoader;
use Idno\Translation\StandaloneTranslator;
use PHPUnit\Framework\TestCase;

/**
 * The installer's pages are drawn in the language of the translation they are given. The catalogue is the test's own, for a language
 * no site ships (`qaa`): nothing here reads what a real translation says.
 */
final class InstallPageTest extends TestCase
{
    /** Forgets the catalogues the translator loaded. */
    protected function tearDown(): void
    {
        CatalogueLoader::forget();
    }

    /** A translator for the locale (the test's own `qaa` by default) over the catalogues in this directory's fixtures. */
    private function translator(string $locale = 'qaa'): StandaloneTranslator
    {
        return new StandaloneTranslator($locale, __DIR__ . '/fixtures/languages');
    }

    /** Catches: an installer that stays English, with `lang="en"`, for a reader whose language it has a catalogue for. */
    public function testTheChecksPageIsDrawnInTheTranslatorsLanguage(): void
    {
        $html = InstallPage::checks($this->translator(), [], 'token', 'nonce');

        self::assertStringContainsString('<html lang="qaa">', $html);
        self::assertStringContainsString('<h1>QAA-CHECKING</h1>', $html);
        self::assertStringContainsString('<title>QAA-CHECKING &middot; Idno</title>', $html);
    }

    /** Catches: the errors beside the fields of a translated form staying English, so that a person cannot read what to fix. */
    public function testAFieldErrorIsShownInTheTranslatorsLanguage(): void
    {
        $problems = (new AdministratorDetails('', '', 'ada@example.com', 'a long enough password', 'a long enough password'))->problems();
        $html = InstallPage::account($this->translator(), ['name' => '', 'handle' => '', 'email' => 'ada@example.com'], $problems, 'field', '/_setup/', 'https://example.com/', 'nonce');

        self::assertSame(2, substr_count($html, 'QAA-CHOOSE-A-USERNAME'), 'in the summary and beside the field');
        self::assertStringContainsString('aria-invalid="true"', $html);
    }

    /** Catches: a language the installer has no catalogue for (a typo, a language not shipped) being printed as the page's `lang` or reading some other file. */
    public function testAnUnknownLanguageIsEnglish(): void
    {
        $html = InstallPage::checks($this->translator('zz'), [], 'token', 'nonce');

        self::assertStringContainsString('<html lang="en">', $html);
        self::assertStringNotContainsString('QAA-CHECKING', $html);
        self::assertStringNotContainsString('lang="zz"', $html);
    }

    /** Catches: a catalogue's text being printed as markup: a translator's `<` or `&` would break the page, or be script in it. */
    public function testATranslationIsTextNeverMarkup(): void
    {
        $html = InstallPage::account($this->translator(), ['name' => '', 'handle' => '', 'email' => ''], [], 'field', '/_setup/', 'https://example.com/', 'nonce');

        self::assertStringContainsString('<h1>QAA-ACCOUNT &lt;b&gt;&amp;&lt;/b&gt;</h1>', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    /** Catches: the count's sentence being looked up as a plain string, so that no language's plural form is ever used (a translated count that is always the singular's). */
    public function testTheNumberOfProblemsPicksTheLanguagesForm(): void
    {
        $one = InstallPage::site($this->translator(), ['title' => '', 'domain' => ''], ['domain' => \Idno\Translation\Message::of('x')], 'token', 'nonce');
        $two = InstallPage::site($this->translator(), ['title' => '', 'domain' => ''], ['title' => \Idno\Translation\Message::of('x'), 'domain' => \Idno\Translation\Message::of('y')], 'token', 'nonce');

        self::assertStringContainsString('QAA-ONE-THING', $one);
        self::assertStringNotContainsString('QAA-SEVERAL-THINGS', $one);
        self::assertStringContainsString('QAA-SEVERAL-THINGS', $two);
    }

    /** Catches: a translator's mistake in a placeholder (a catalogue asking for values the page has not got) stopping the installer with an error, on the one page that has to work. */
    public function testATranslationThatDoesNotFitItsValuesIsShownInEnglishNotAsAnError(): void
    {
        $html = InstallPage::checks($this->translator(), [], 'token', 'nonce');

        self::assertStringContainsString('<button type="submit">', $html);
        self::assertStringNotContainsString('QAA-BAD', $html);
    }

    /** Catches: a catalogue that cannot be read (damaged, or empty) drawing an English page that claims, to a screen reader, to be in another language. */
    public function testAnUnreadableCatalogueGivesAnEnglishPageThatSaysItIsEnglish(): void
    {
        $directory = sys_get_temp_dir() . '/idno-unreadable-' . bin2hex(random_bytes(6));
        mkdir($directory . '/qxx/LC_MESSAGES', 0755, true);
        file_put_contents($directory . '/qxx/LC_MESSAGES/idno.po', "msgid \"unterminated\nmsgstr \n");
        try {
            $html = InstallPage::checks(new StandaloneTranslator('qxx', $directory), [], 'token', 'nonce');
        } finally {
            unlink($directory . '/qxx/LC_MESSAGES/idno.po');
            rmdir($directory . '/qxx/LC_MESSAGES');
            rmdir($directory . '/qxx');
            rmdir($directory);
        }

        self::assertStringContainsString('<html lang="en">', $html);
    }

    /** Catches: a request for `fr-CA` served by the `fr` catalogue being tagged `fr` (or `fr_CA`, which is not a language tag). */
    public function testARegionalRequestKeepsItsRegionInLangAsALanguageTag(): void
    {
        $html = InstallPage::checks($this->translator('qaa_QQ'), [], 'token', 'nonce');

        self::assertStringContainsString('<html lang="qaa-QQ">', $html);
        self::assertStringContainsString('QAA-CHECKING', $html);
    }
}
