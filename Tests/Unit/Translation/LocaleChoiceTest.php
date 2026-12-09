<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\LocaleChoice;
use PHPUnit\Framework\TestCase;

final class LocaleChoiceTest extends TestCase
{
    /** Catches: a site that chose a language for everyone being shown in the language of whichever browser arrives. */
    public function testTheSiteLanguageWinsOverTheBrowser(): void
    {
        $this->assertSame('sw_KE', LocaleChoice::forRequest(null, 'sw_KE', 'fr-FR,fr;q=0.9'));
    }

    /** Catches: a site that chose no language (every existing site) losing the browser's rule it has always had. */
    public function testWithoutASiteLanguageTheBrowserChooses(): void
    {
        $this->assertSame('fr_FR', LocaleChoice::forRequest(null, null, 'fr-FR,fr;q=0.9'));
        $this->assertSame('fr_FR', LocaleChoice::forRequest(null, '', 'fr-FR'), 'a site language that is empty is none');
        $this->assertSame('en_US', LocaleChoice::forRequest(null, null, null), 'nothing asked for is English');
    }

    /** Catches: a member who set their own language being shown the site's. */
    public function testAMembersOwnLanguageWinsOverTheSites(): void
    {
        $this->assertSame('de_DE', LocaleChoice::forRequest('de_DE', 'sw_KE', 'fr'));
        $this->assertSame('sw_KE', LocaleChoice::forRequest('', 'sw_KE', 'fr'), 'a member with no language of their own has the site\'s');
    }

    /** Catches: `language = '../x'` in config.ini (or a member's stored value) reaching a catalogue path. */
    public function testASiteLanguageThatIsNoLocaleIsIgnored(): void
    {
        $this->assertSame('fr_FR', LocaleChoice::forRequest(null, '../x', 'fr-FR'));
        $this->assertSame('fr_FR', LocaleChoice::forRequest('../../etc/passwd', '../x', 'fr-FR'));
    }

    /** Catches: a terminal in French being answered in English, or one with no language setting in something else. */
    public function testTheConsoleReadsTheEnvironment(): void
    {
        $this->assertSame('fr_FR', LocaleChoice::forConsole(['LANG' => 'fr_FR.UTF-8']));
        $this->assertSame('de', LocaleChoice::forConsole(['LANGUAGE' => 'de:fr', 'LANG' => 'fr_FR.UTF-8']));
        $this->assertSame('en_US', LocaleChoice::forConsole([]));
        $this->assertSame('en_US', LocaleChoice::forConsole(['LANG' => 'C']));
    }
}
