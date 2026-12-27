<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueLoader;
use Idno\Translation\Message;
use Idno\Translation\StandaloneTranslator;
use PHPUnit\Framework\TestCase;

/**
 * The translator of the installer and the upgrade pages, which runs without the site's settings: it picks the language from the visitor's browser and the shipped catalogues.
 */
final class StandaloneTranslatorTest extends TestCase
{
    private string $directory = '';

    /** Deletes the catalogue the test wrote and makes the catalogue loader forget what it loaded. */
    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            @unlink($this->directory . '/zh_CN/LC_MESSAGES/idno.po');
            @rmdir($this->directory . '/zh_CN/LC_MESSAGES');
            @rmdir($this->directory . '/zh_CN');
            @rmdir($this->directory);
        }
        CatalogueLoader::forget();
    }

    /** Catches: the installer, which has no site settings, written in Simplified Chinese for a visitor whose browser asks for Traditional. */
    public function testTheInstallerIsInEnglishForATraditionalChineseVisitorWhenOnlySimplifiedShips(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-standalone-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/zh_CN/LC_MESSAGES', 0777, true);
        file_put_contents($this->directory . '/zh_CN/LC_MESSAGES/idno.po', "msgid \"Hello!\"\nmsgstr \"你好！\"\n");

        $this->assertSame('en_US', (new StandaloneTranslator('zh_TW', $this->directory))->locale());
        $this->assertSame('en_US', (new StandaloneTranslator('zh_Hant', $this->directory))->locale());
        $this->assertSame('zh_SG', (new StandaloneTranslator('zh_SG', $this->directory))->locale());
    }

    /** Catches: an installer page that lists what is missing with the English comma in a language that writes its own, or that fails on a faulty translation of the separator. */
    public function testAListOfMissingThingsUsesTheLanguagesOwnSeparatorAndNeverFailsOnAFaultyTranslation(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-standalone-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/zh_CN/LC_MESSAGES', 0777, true);
        $catalogue = $this->directory . '/zh_CN/LC_MESSAGES/idno.po';
        $list = Message::joined(Message::verbatim('a'), Message::verbatim('b'), Message::verbatim('c'));

        file_put_contents($catalogue, "msgid \"%1\$s, %2\$s\"\nmsgstr \"%1\$s、%2\$s\"\n");
        $this->assertSame('a、b、c', $list->translated(new StandaloneTranslator('zh_CN', $this->directory)));
        $this->assertSame('a, b, c', $list->english());

        CatalogueLoader::forget();
        file_put_contents($catalogue, "msgid \"%1\$s, %2\$s\"\nmsgstr \"%1\$s、%2\$s、%3\$s\"\n");
        $this->assertSame('a, b, c', $list->translated(new StandaloneTranslator('zh_CN', $this->directory)));
    }

    /** Catches: an installer page whose first sentence is a counted one ("%d things are missing") appearing in English in a language that has a catalogue. */
    public function testACountedSentenceIsTranslatedEvenWhenItIsTheFirstThingTheInstallerSays(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-standalone-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/zh_CN/LC_MESSAGES', 0777, true);
        file_put_contents(
            $this->directory . '/zh_CN/LC_MESSAGES/idno.po',
            "msgid \"%d thing\"\nmsgid_plural \"%d things\"\nmsgstr[0] \"%d 件事\"\n"
        );

        $translator = new StandaloneTranslator('zh_CN', $this->directory);

        $this->assertSame('3 件事', $translator->plural('%d thing', '%d things', 3));
    }
}
