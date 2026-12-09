<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueLoader;
use Idno\Translation\StandaloneTranslator;
use PHPUnit\Framework\TestCase;

final class StandaloneTranslatorTest extends TestCase
{
    private string $directory = '';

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
}
