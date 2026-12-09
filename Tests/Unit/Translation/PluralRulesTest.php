<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\PluralRules;
use PHPUnit\Framework\TestCase;

final class PluralRulesTest extends TestCase
{
    /** Catches: "0 étoiles" chosen where French reads "0 étoile" (French counts 0 and 1 as singular). */
    public function testFrenchUsesTheFirstFormForZeroAndOne(): void
    {
        $this->assertSame(0, PluralRules::index('fr_FR', 0));
        $this->assertSame(0, PluralRules::index('fr_FR', 1));
        $this->assertSame(1, PluralRules::index('fr_FR', 2));
        $this->assertSame(1, PluralRules::index('fr', 5));
        $this->assertSame(2, PluralRules::count('fr_CA'));
    }

    /** Catches: a Japanese page showing the English plural for any count but one. */
    public function testALanguageWithOneFormAlwaysUsesIt(): void
    {
        foreach (['ja_JP', 'ko_KR', 'zh_CN', 'zh_Hant_TW', 'ms_MY'] as $locale) {
            foreach ([0, 1, 2, 11, 100] as $count) {
                $this->assertSame(0, PluralRules::index($locale, $count), $locale . ' ' . $count);
            }
            $this->assertSame(1, PluralRules::count($locale), $locale);
            $this->assertTrue(PluralRules::servesOnlyOne($locale, 0));
            $this->assertFalse(PluralRules::servesOnlyOne($locale, 1));
        }
    }

    /** Catches: a language Idno has no rule for (or a malformed locale) failing instead of reading "1 star, 2 stars". */
    public function testAnUnknownLanguageFollowsTheEnglishRule(): void
    {
        foreach (['xx_YY', 'en_US', 'de', 'sw_KE', 'nl_NL', 'es_ES', '', 'not a locale'] as $locale) {
            $this->assertSame(0, PluralRules::index($locale, 1), $locale);
            $this->assertSame(1, PluralRules::index($locale, 0), $locale);
            $this->assertSame(1, PluralRules::index($locale, 2), $locale);
            $this->assertSame(2, PluralRules::count($locale), $locale);
            $this->assertFalse(PluralRules::servesOnlyOne($locale, 0));
        }
    }

    /** Catches: "-1 hours" (a timezone one hour behind is one hour, not "hours"). */
    public function testANegativeCountChoosesByItsSize(): void
    {
        $this->assertSame(0, PluralRules::index('en_US', -1));
        $this->assertSame(1, PluralRules::index('en_US', -2));
        $this->assertSame(0, PluralRules::index('fr_FR', -1));
    }

    /** Catches: a catalogue header written from the wrong rule, so a translator's tool shows the wrong number of forms. */
    public function testTheHeaderNamesTheNumberOfFormsAndTheRule(): void
    {
        $this->assertSame('nplurals=2; plural=(n != 1);', PluralRules::header('en_US'));
        $this->assertSame('nplurals=2; plural=(n > 1);', PluralRules::header('fr_FR'));
        $this->assertSame('nplurals=1; plural=0;', PluralRules::header('ja_JP'));
    }
}
