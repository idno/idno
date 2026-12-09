<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Legacy\LegacyTemplateTranslation;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;

final class LegacyTemplateTranslationTest extends TestCase
{
    public function testItTranslatesThroughTheSitesLanguageAndFetchesItWhenFirstUsed(): void
    {
        $fetched = 0;
        $translation = new LegacyTemplateTranslation(static function () use (&$fetched) {
            ++$fetched;

            return Idno::site()->language();
        });

        $this->assertSame(0, $fetched, 'nothing is fetched when the adapter is built');
        $this->assertSame('Hello <b>', $translation->translate('Hello %s', ['<b>']), 'a string with no translation is itself, substituted, and not escaped here');
        $this->assertSame(1, $fetched);
    }

    /** Catches: the templates' plural and locale answering differently from the language service a PHP caller uses. */
    public function testItAsksTheSitesLanguageForPluralsAndTheServedLocale(): void
    {
        $translation = new LegacyTemplateTranslation(static fn () => Idno::site()->language());

        $this->assertSame(Idno::site()->language()->plural('%d star', '%d stars', 1), $translation->plural('%d star', '%d stars', 1));
        $this->assertSame(Idno::site()->language()->plural('%d star', '%d stars', 3, [3]), $translation->plural('%d star', '%d stars', 3));
        $this->assertSame(Idno::site()->language()->servedLocale(), $translation->locale());
    }
}
