<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\CatalogueLoader;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Reading translation catalogues from `.po` and `.mo` files: the order in which a locale is looked up, regional fallbacks, plural forms,
 * review state, hostile or broken files, and how many parsed catalogues are kept.
 */
final class CatalogueLoaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures';

    /** @var list<string> */
    private array $temporary = [];

    /** Deletes the copies of the fixtures and forgets the catalogues the loader kept. */
    protected function tearDown(): void
    {
        foreach ($this->temporary as $directory) {
            self::remove($directory);
        }
        $this->temporary = [];
        CatalogueLoader::forget();
    }

    /**
     * Delete a file, or a folder and everything in it.
     *
     * @param string $path the file or folder to delete
     */
    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /** A private copy of a fixture directory, so that a test never shares a loaded catalogue with another. */
    private function copyOf(string $fixture): string
    {
        $target = sys_get_temp_dir() . '/idno-catalogue-' . bin2hex(random_bytes(6));
        $this->temporary[] = $target;
        $copy = static function (string $from, string $to) use (&$copy): void {
            mkdir($to, 0777, true);
            foreach (scandir($from) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
            }
        };
        $copy(self::FIXTURES . '/' . $fixture, $target);

        return $target;
    }

    /**
     * A loader that logs to a list the test can read.
     *
     * @return array{CatalogueLoader, \ArrayObject<int, array{string, string}>} the loader and the list of what it logged, as level and message
     */
    private static function loader(): array
    {
        $log = new \ArrayObject();
        $logger = new class ($log) extends AbstractLogger {
            /**
             * Records every line logged, as the level and the message.
             *
             * @param \ArrayObject<int, array{string, string}> $log the list the lines are added to
             */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            /**
             * Records the line.
             *
             * @param mixed $level the level the line was logged at
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->log[] = [(string) $level, (string) $message];
            }
        };

        return [new CatalogueLoader($logger), $log];
    }

    /**
     * Catches: a process that reads many languages in turn (mails, address lookups) keeping every parsed catalogue in memory for its life,
     * while an evicted catalogue still reads back right.
     */
    public function testReadingManyLocalesInTurnKeepsABoundedNumberOfParsedCatalogues(): void
    {
        $directory = $this->copyOf('regional');
        foreach (['de_DE' => 'Hallo', 'nl_NL' => 'Hallo!', 'es_ES' => 'Hola', 'ja_JP' => 'Kon'] as $locale => $text) {
            mkdir($directory . '/' . $locale . '/LC_MESSAGES', 0777, true);
            file_put_contents($directory . '/' . $locale . '/LC_MESSAGES/test.po', "msgid \"\"\nmsgstr \"\"\n\"Language: {$locale}\\n\"\n\nmsgid \"Hi\"\nmsgstr \"{$text}\"\n");
        }
        $loader = new CatalogueLoader();
        foreach (['de_DE', 'nl_NL', 'es_ES', 'ja_JP'] as $locale) {
            $loader->load($directory, 'test', $locale);
            $this->assertLessThanOrEqual(2, CatalogueLoader::retained());
        }
        $this->assertSame(2, CatalogueLoader::retained());
        $this->assertSame(['Hi' => 'Hallo'], $loader->load($directory, 'test', 'de_DE'), 'an evicted catalogue is read again');

        $loader->load($directory, 'test', 'ja_JP');
        CatalogueLoader::keepOnly('ja_JP');
        $this->assertSame(1, CatalogueLoader::retained());
    }

    /**
     * Catches: the language list showing a reviewed language as machine translated (or the reverse), because the mark was read from the wrong
     * place or a language fell back to another's.
     */
    public function testTheReviewStateIsTheHeadersAndAnEntryCannotFakeIt(): void
    {
        $directory = $this->copyOf('regional');
        $write = static function (string $locale, string $text) use ($directory): void {
            @mkdir($directory . '/' . $locale . '/LC_MESSAGES', 0777, true);
            file_put_contents($directory . '/' . $locale . '/LC_MESSAGES/test.po', $text);
        };
        $write('de_DE', "msgid \"\"\nmsgstr \"\"\n\"X-Idno-Review: reviewed\\n\"\n\nmsgid \"A\"\nmsgstr \"B\"\n");
        $write('nl_NL', "msgid \"\"\nmsgstr \"\"\n\"X-Idno-Review: machine\\n\"\n\nmsgid \"X-Idno-Review: reviewed\\n\"\nmsgstr \"B\"\n");
        $write('es_ES', "msgid \"\"\nmsgstr \"\"\n\"Language: es_ES\\n\"\n\nmsgid \"A\"\nmsgstr \"B\"\n");
        $write('ja_JP', "msgid \"\"\nmsgstr \"\"\n\"X-Idno-Review: approved\\n\"\n");

        $loader = new CatalogueLoader();

        $this->assertSame('reviewed', $loader->reviewState($directory, 'test', 'de_DE'));
        $this->assertSame('machine', $loader->reviewState($directory, 'test', 'nl_NL'));
        $this->assertNull($loader->reviewState($directory, 'test', 'es_ES'), 'no mark');
        $this->assertNull($loader->reviewState($directory, 'test', 'ja_JP'), 'a mark that is neither state');
        $this->assertNull($loader->reviewState($directory, 'test', 'ko_KR'), 'no catalogue');
        $this->assertSame('reviewed', $loader->reviewState($directory, 'test', 'de'), 'the language finds its region\'s file, as a page does');
    }

    public function testReadsAPoFile(): void
    {
        $strings = (new CatalogueLoader())->load(self::FIXTURES . '/po', 'test', 'fr_FR');

        $this->assertSame('%s a dit bonjour', $strings['%s said hello']);
        $this->assertSame('Bonjour !', $strings['Hello!']);
        $this->assertSame('Dites « salut »', $strings['Say "hi"']);
    }

    public function testReadsAMoFileWhenThereIsNoPo(): void
    {
        $strings = (new CatalogueLoader())->load(self::FIXTURES . '/mo', 'test', 'fr_FR');

        $this->assertSame('Bonjour !', $strings['Hello!']);
        $this->assertSame('%s a dit bonjour', $strings['%s said hello']);
    }

    public function testThePoWinsOverTheMo(): void
    {
        $strings = (new CatalogueLoader())->load(self::FIXTURES . '/both', 'test', 'fr_FR');

        $this->assertSame('Bonjour du po', $strings['Hello!']);
    }

    public function testARegionalLocaleFallsBackToItsLanguage(): void
    {
        $loader = new CatalogueLoader();

        $this->assertSame('Bonjour !', $loader->load(self::FIXTURES . '/regional', 'test', 'fr_CA')['Hello!']);
        $this->assertSame('Bonjour !', $loader->load(self::FIXTURES . '/regional', 'test', 'fr')['Hello!']);
        $this->assertSame([], $loader->load(self::FIXTURES . '/regional', 'test', 'de_DE'));
    }

    public function testALanguageOrAnotherRegionFindsTheFirstRegionalCatalogue(): void
    {
        $loader = new CatalogueLoader();

        $this->assertSame('Bonjour !', $loader->load(self::FIXTURES . '/po', 'test', 'fr')['Hello!'], 'fr finds fr_FR');
        $this->assertSame('Bonjour !', $loader->load(self::FIXTURES . '/po', 'test', 'fr_CA')['Hello!'], 'fr_CA finds fr_FR');
        $this->assertTrue($loader->has(self::FIXTURES . '/po', 'test', 'fr'));
        $this->assertTrue($loader->has(self::FIXTURES . '/po', 'test', 'fr_CA'));
        $this->assertSame([], $loader->load(self::FIXTURES . '/po', 'test', 'de'), 'de finds nothing');
        $this->assertFalse($loader->has(self::FIXTURES . '/po', 'test', 'de'));
    }

    public function testTheLookupOrderIsTheExactLocaleThenTheLanguageThenTheFirstRegionSorted(): void
    {
        $directory = $this->copyOf('po'); // fr_FR
        $write = static function (string $locale, string $text) use ($directory): void {
            mkdir($directory . '/' . $locale . '/LC_MESSAGES', 0777, true);
            file_put_contents($directory . '/' . $locale . '/LC_MESSAGES/test.po', "msgid \"Hello!\"\nmsgstr \"" . $text . "\"\n");
        };
        $write('fr_BE', 'belge');
        $loader = new CatalogueLoader();

        $this->assertSame('belge', $loader->load($directory, 'test', 'fr')['Hello!'], 'the first region in sorted order');
        $this->assertSame('belge', $loader->load($directory, 'test', 'fr_CA')['Hello!']);
        $this->assertSame('Bonjour !', $loader->load($directory, 'test', 'fr_FR')['Hello!'], 'the exact locale first');

        $write('fr', 'neutre');
        CatalogueLoader::forget();
        $this->assertSame('neutre', $loader->load($directory, 'test', 'fr_CA')['Hello!'], 'then the language');
        $this->assertSame('neutre', $loader->load($directory, 'test', 'fr')['Hello!']);

        $write('fr_CA', 'canadien');
        CatalogueLoader::forget();
        $this->assertSame('canadien', $loader->load($directory, 'test', 'fr_CA')['Hello!'], 'the exact locale before the language');
    }

    public function testAHostileDirectoryNameIsIgnored(): void
    {
        $directory = $this->copyOf('po');
        rename($directory . '/fr_FR', $directory . '/fr_FR.bak');
        foreach (['fr_a b', 'fr_$(id)', "fr_x\ny", 'fr_', 'fr__FR', 'fr_ABCDEFGHIJ'] as $name) {
            @mkdir($directory . '/' . $name . '/LC_MESSAGES', 0777, true);
            @copy($directory . '/fr_FR.bak/LC_MESSAGES/test.po', $directory . '/' . $name . '/LC_MESSAGES/test.po');
        }
        $loader = new CatalogueLoader();

        $this->assertSame([], $loader->load($directory, 'test', 'fr'));
        $this->assertFalse($loader->has($directory, 'test', 'fr_CA'));
    }

    /** Catches: a plural string shown with its forms joined by a bar, or only its first form, once a count is shown. */
    public function testAPluralEntryIsReadWithEachOfItsForms(): void
    {
        [$loader, $log] = self::loader();
        $directory = $this->copyOf('plural');

        $po = $loader->load($directory, 'test', 'fr_FR');
        $plurals = $loader->loadPlurals($directory, 'test', 'fr_FR');

        $this->assertSame(["%d fichier", "%d fichiers"], $plurals["%d file\0%d files"]);
        $this->assertArrayNotHasKey('%d file|%d files', $po, 'a plural entry is not a singular one');
        $this->assertSame('Ceci | cela', $po['This | that'], 'a bar in an ordinary translation is untouched');
        $this->assertSame('Bonjour|Salut', $po['Pipe|source'], 'and in an ordinary source string');
        $this->assertSame('Ligne un et deux', $po['Multi line']);
        $this->assertArrayNotHasKey('Fuzzy one', $po);
        $this->assertCount(0, $log, 'a plural entry is no longer a warning');
    }

    /** Catches: a blank where a count should read, when a translator filled one form of a plural entry and not the other. */
    public function testAPluralEntryWithAnEmptyFormIsLeftOut(): void
    {
        $directory = $this->copyOf('plural');
        $more = "\nmsgid \"%d cat\"\nmsgid_plural \"%d cats\"\nmsgstr[0] \"%d chat\"\nmsgstr[1] \"\"\n\n"
            . "#, fuzzy\nmsgid \"%d dog\"\nmsgid_plural \"%d dogs\"\nmsgstr[0] \"%d chien\"\nmsgstr[1] \"%d chiens\"\n\n"
            . "msgctxt \"x\"\nmsgid \"%d bird\"\nmsgid_plural \"%d birds\"\nmsgstr[0] \"%d oiseau\"\nmsgstr[1] \"%d oiseaux\"\n";
        file_put_contents($directory . '/fr_FR/LC_MESSAGES/test.po', $more, FILE_APPEND);

        $plurals = (new CatalogueLoader())->loadPlurals($directory, 'test', 'fr_FR');

        $this->assertArrayNotHasKey("%d cat\0%d cats", $plurals);
        $this->assertArrayNotHasKey("%d dog\0%d dogs", $plurals, 'a fuzzy entry is not read');
        $this->assertArrayNotHasKey("%d bird\0%d birds", $plurals, 'a context entry is not read: Idno has no context lookup');
        $this->assertArrayHasKey("%d file\0%d files", $plurals);
    }

    /**
     * Catches: a reader in Taiwan, Hong Kong or Macau, or one who asked for the Traditional script, shown a Simplified catalogue they did not
     * ask for; and a site's own Traditional catalogue refused.
     */
    public function testATraditionalChineseReaderIsNotGivenSimplified(): void
    {
        $directory = sys_get_temp_dir() . '/idno-catalogue-' . bin2hex(random_bytes(6));
        $this->temporary[] = $directory;
        mkdir($directory . '/zh_CN/LC_MESSAGES', 0777, true);
        file_put_contents($directory . '/zh_CN/LC_MESSAGES/test.po', "msgid \"Hello!\"\nmsgstr \"你好！\"\n");
        $loader = new CatalogueLoader();

        foreach (['zh_TW', 'zh_HK', 'zh_MO', 'zh_Hant', 'zh_Hant_TW', 'zh_Hant_CN'] as $traditional) {
            $this->assertFalse($loader->has($directory, 'test', $traditional), $traditional . ' finds nothing');
            $this->assertSame([], $loader->load($directory, 'test', $traditional), $traditional . ' is shown English');
        }
        foreach (['zh', 'zh_CN', 'zh_SG', 'zh_MY', 'zh_Hans', 'zh_Hans_HK', 'zh_Hans_TW'] as $simplified) {
            $this->assertSame('你好！', $loader->load($directory, 'test', $simplified)['Hello!'], $simplified . ' finds zh_CN');
        }

        mkdir($directory . '/zh_TW/LC_MESSAGES', 0777, true);
        file_put_contents($directory . '/zh_TW/LC_MESSAGES/test.po', "msgid \"Hello!\"\nmsgstr \"你好！（繁）\"\n");
        $this->assertSame('你好！（繁）', $loader->load($directory, 'test', 'zh_TW')['Hello!'], 'a Traditional catalogue the site has is found');
        $this->assertSame('你好！', $loader->load($directory, 'test', 'zh')['Hello!'], 'zh still finds zh_CN');
        $this->assertSame('你好！', $loader->load($directory, 'test', 'zh_CN')['Hello!'], 'zh_CN still finds zh_CN');
    }

    /** Catches: a site that adds a language directory not being offered it (the locales a domain holds are listed). */
    public function testTheLocalesOfADomainAreListed(): void
    {
        $directory = $this->copyOf('po');
        mkdir($directory . '/de_DE/LC_MESSAGES', 0777, true);
        file_put_contents($directory . '/de_DE/LC_MESSAGES/test.po', "msgid \"a\"\nmsgstr \"b\"\n");
        mkdir($directory . '/es_ES/LC_MESSAGES', 0777, true);
        file_put_contents($directory . '/es_ES/LC_MESSAGES/other.po', "msgid \"a\"\nmsgstr \"b\"\n");

        $this->assertSame(['de_DE', 'fr_FR'], (new CatalogueLoader())->locales($directory, 'test'));
    }

    /**
     * Catches: a plural row of a compiled catalogue shown as "singular|plural" text; a row the loader cannot tell from a singular one is left
     * out.
     */
    public function testAMoFilePluralRowIsLeftOut(): void
    {
        [$loader, $log] = self::loader();
        $mo = $loader->load(self::FIXTURES . '/plural-mo', 'test', 'fr_FR');

        $this->assertArrayNotHasKey('%d file|%d files', $mo);
        $this->assertSame('Ceci | cela', $mo['This | that']);
        $this->assertSame([], $loader->loadPlurals(self::FIXTURES . '/plural-mo', 'test', 'fr_FR'));
        $this->assertCount(0, $log);
    }

    public function testAMoFileThatIsNotACatalogueIsEmptyAndWarns(): void
    {
        $valid = (string) file_get_contents(self::FIXTURES . '/mo/fr_FR/LC_MESSAGES/test.mo');
        foreach (['truncated' => substr($valid, 0, 40), 'tiny' => 'abc', 'a huge count' => substr_replace($valid, pack('V', 0x7FFFFFFF), 8, 4)] as $name => $bytes) {
            [$loader, $log] = self::loader();
            $directory = $this->copyOf('malformed');
            file_put_contents($directory . '/fr_FR/LC_MESSAGES/test.mo', $bytes);

            $this->assertSame([], $loader->load($directory, 'test', 'fr_FR'), $name);
            $this->assertCount(1, $log, $name);
        }
    }

    public function testAMalformedPoDoesNotThrow(): void
    {
        $directory = $this->copyOf('po');
        file_put_contents($directory . '/fr_FR/LC_MESSAGES/test.po', "msgid \"a\"\nmsgstr \"b\"\n\0\xff msgid msgid\n\"unterminated");

        $this->assertIsArray((new CatalogueLoader())->load($directory, 'test', 'fr_FR'));
    }

    public function testAnEmptyTranslationIsLeftOut(): void
    {
        $strings = (new CatalogueLoader())->load(self::FIXTURES . '/po', 'test', 'fr_FR');

        $this->assertArrayNotHasKey('Not translated yet', $strings);
        $this->assertArrayNotHasKey('', $strings, 'the header is not a string');
    }

    public function testALocaleThatIsNotOneNeverReachesTheFilesystem(): void
    {
        $directory = $this->copyOf('po');
        mkdir($directory . '/escape/LC_MESSAGES', 0777, true);
        copy($directory . '/fr_FR/LC_MESSAGES/test.po', $directory . '/escape/LC_MESSAGES/test.po');

        $loader = new CatalogueLoader();
        foreach (['../escape', 'fr_FR/../escape', "fr_FR\0", "fr_FR\n", 'fr_FR/', '', '.', '..', 'fr FR'] as $locale) {
            $this->assertSame([], $loader->load($directory . '/fr_FR', 'test', $locale), json_encode($locale));
            $this->assertSame([], $loader->load($directory, 'test', $locale), json_encode($locale));
        }
        $this->assertSame([], $loader->load($directory, '../test', 'fr_FR'), 'nor does a domain that is not one');
    }

    public function testACatalogueIsReadOncePerFile(): void
    {
        $directory = $this->copyOf('po');
        $loader = new CatalogueLoader();
        $file = $directory . '/fr_FR/LC_MESSAGES/test.po';
        $first = $loader->load($directory, 'test', 'fr_FR');

        // Same size, same modification time, other contents: only a kept catalogue can answer as before.
        $mtime = filemtime($file);
        file_put_contents($file, str_replace('Bonjour', 'Bonsoir', (string) file_get_contents($file)));
        touch($file, $mtime);
        clearstatcache();

        $this->assertSame($first, $loader->load($directory, 'test', 'fr_FR'), 'the loaded catalogue is kept for the process');
        CatalogueLoader::forget();
        $this->assertSame('Bonsoir !', $loader->load($directory, 'test', 'fr_FR')['Hello!']);
    }

    public function testHasCatalogueLooksAtTheFilesAndReadsNothing(): void
    {
        $loader = new CatalogueLoader();
        $directory = $this->copyOf('malformed');

        $this->assertTrue($loader->has($directory, 'test', 'fr_FR'));
        $this->assertTrue($loader->has(self::FIXTURES . '/regional', 'test', 'fr_CA'));
        $this->assertFalse($loader->has(self::FIXTURES . '/regional', 'test', 'de_DE'));
        $this->assertFalse($loader->has(self::FIXTURES . '/regional', 'test', '../x'));
    }

    /** Catches: a bundled catalogue that stopped loading (a parser that chokes on the files the site ships). */
    public function testTheBundledCataloguesLoad(): void
    {
        $root = dirname(__DIR__, 3);
        $loader = new CatalogueLoader();

        $this->assertNotSame([], $loader->load($root . '/IdnoPlugins/Event/languages', 'event', 'fr_FR'));
        $this->assertNotSame([], $loader->load($root . '/IdnoPlugins/Checkin/languages', 'checkin', 'fr_FR'));
    }
}
