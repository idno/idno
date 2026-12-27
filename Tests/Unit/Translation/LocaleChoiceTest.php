<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\LocaleChoice;
use Idno\Translation\StandaloneTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * How the language of a request is chosen: a member's own choice, then the site's, then the browser's list; invalid site values are ignored, and the console reads the environment.
 */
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

    /**
     * Catches: a reader whose first language is not shipped but whose second is (`id,ms;q=0.8` with Malay shipped) being shown English, on the site and in the
     * installer; `en` listed before a shipped language still meaning English; and a Traditional Chinese reader being shown Simplified through a bare `zh`.
     */
    public function testAReaderWhoseSecondLanguageShipsGetsItInsteadOfEnglish(): void
    {
        $project = sys_get_temp_dir() . '/idno-choice-' . bin2hex(random_bytes(6));
        foreach (['ms_MY', 'zh_CN'] as $locale) {
            mkdir($project . '/languages/' . $locale . '/LC_MESSAGES', 0777, true);
            file_put_contents($project . '/languages/' . $locale . '/LC_MESSAGES/idno.po', "msgid \"Hello!\"\nmsgstr \"x\"\n");
        }
        try {
            $serves = LocaleChoice::servedBy($project . '/languages');
            $this->assertSame('ms', LocaleChoice::forRequest(null, null, 'id,ms;q=0.8', $serves));
            $this->assertSame('ms', LocaleChoice::forRequest(null, null, 'ca,id;q=0.9,ms;q=0.8', $serves), 'any later entry, not only the second');
            $this->assertSame('ms', LocaleChoice::forRequest(null, null, 'id;q=0.5,ms;q=0.9', $serves), 'in the order of weight');
            $this->assertSame('en', LocaleChoice::forRequest(null, null, 'en,ms;q=0.8', $serves), 'English listed first is English');
            $this->assertSame('en', LocaleChoice::forRequest(null, null, 'zh-TW,zh;q=0.9,en;q=0.5', $serves), 'Simplified is never the stand-in for a Traditional reader');
            $this->assertSame('zh_CN', LocaleChoice::forRequest(null, null, 'zh-TW,zh-CN;q=0.9', $serves), 'unless the reader names it');
            $this->assertSame('pt_BR', LocaleChoice::forRequest(null, null, 'pt-BR,fr;q=0.5', $serves), 'a language nothing here serves at all is left as asked, for a catalogue a plugin adds');
            $this->assertSame('ms', LocaleChoice::forRequest(null, null, 'ms', null), 'with no way to tell what is served the first language is taken as before');

            $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => 'id,ms;q=0.8']);
            $this->assertSame('ms', StandaloneTranslator::forRequest($request, $project, null)->locale(), 'the installer');
        } finally {
            foreach (['ms_MY', 'zh_CN'] as $locale) {
                @unlink($project . '/languages/' . $locale . '/LC_MESSAGES/idno.po');
                @rmdir($project . '/languages/' . $locale . '/LC_MESSAGES');
                @rmdir($project . '/languages/' . $locale);
            }
            @rmdir($project . '/languages');
            @rmdir($project);
        }
    }
}
