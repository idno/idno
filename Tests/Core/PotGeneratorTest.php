<?php

namespace Tests\Core;

use Idno\Core\PotGenerator;
use Idno\Translation\PoFile;
use PHPUnit\Framework\TestCase;

/**
 * Extracting translatable strings from PHP source and templates into the catalogue template.
 */
class PotGeneratorTest extends TestCase
{

    private PotGenerator $generator;

    /**
     * Makes a fresh generator.
     */
    protected function setUp(): void
    {
        $this->generator = new PotGenerator();
    }

    public function testAContentTypesTitlesAreExtractedFromItsPropertyDeclarations()
    {
        $code = "<?php namespace IdnoPlugins\\Foo; class ContentType extends \\Idno\\Common\\ContentType {\n    public \$title = 'Event';\n    public \$category_title = \"Events\";\n    public \$other = 'Not a title';\n}";
        $this->generator->extractFromSource($code, 'ContentType.php');
        $strings = $this->generator->getStrings();

        $this->assertSame(['Event', 'Events'], array_keys($strings));
        $this->assertSame(2, $strings['Event'][0]['line']);
        $this->assertSame(3, $strings['Events'][0]['line']);
    }

    public function testOnlyAPropertyDeclarationOfAContentTypeIsExtracted()
    {
        $code = <<<'PHP'
        <?php
        class Thing extends \Idno\Common\ContentType {
            public $title = 'Declared';
            protected static $category_title = 'Declared static';
            var $title2 = 'x';
            public ?string $typed = 'Not a title';
            public string $title = 'Typed';
            private static ?string $category_title = 'Private typed';

            public function make()
            {
                $title = 'A local variable';
                $category_title = 'Another local';
                $this->title = 'An assignment';
                self::$title = 'A static assignment';
            }
        }
        PHP;
        $this->generator->extractFromSource($code, 'Thing.php');

        $this->assertSame(['Declared', 'Declared static', 'Typed', 'Private typed'], array_keys($this->generator->getStrings()));
    }

    public function testAConcatenationInADeclarationIsNotATranslatableString()
    {
        $code = "<?php class Thing extends ContentType { public \$title = 'Event' . self::SUFFIX; public \$category_title = 'A' . 'B'; public \$more = 1; }";
        $this->generator->extractFromSource($code, 'Thing.php');

        $this->assertSame([], $this->generator->getStrings());
    }

    public function testATitlePropertyOfAClassThatIsNotAContentTypeIsNotExtracted()
    {
        $this->generator->extractFromSource("<?php class Page extends Base { public \$title = 'Not translated'; }", 'Page.php');
        $this->generator->extractFromSource("<?php class ContentType { public \$title = 'The base class'; }", 'Base.php');
        $this->generator->extractFromSource("<?php class Other extends NotAContentTypeAtAll { public \$title = 'Nor this'; }", 'Other.php');

        $this->assertSame([], $this->generator->getStrings());
    }

    // The controllers write their messages through `$this->translation->translate('...')`: a catalogue that left them out would start translators without them
    /**
     * Catches: a page's helper (`say('Saved.')`) that translates the text it is given, whose English is in no catalogue because no
     * `translate()` call holds it, so no language can translate it.
     */
    public function testALiteralGivenToAMarkedHelperIsExtracted()
    {
        $code = <<<'PHP'
        <?php
        final class Pages {
            private function say(string $first, #[\Idno\Translation\TranslatedText] string $text, array $subs = []): string
            {
                return $this->translation->translate($text, $subs);
            }
            private function plain(string $text): string { return $text; }
            public function page(): void
            {
                // translators: the name of the member
                $this->say('x', '%s was removed.', [$name]);
                $this->say('x', "It's gone", );
                $this->say('x', $variable);
                $this->say('x', 'Joined ' . $suffix);
                $this->plain('Not extracted');
                $this->other('x', 'Not a helper');
            }
        }
        PHP;
        $this->generator->extractFromSource($code, 'Pages.php');
        $strings = $this->generator->getStrings();

        $this->assertSame(['%s was removed.', "It's gone"], array_keys($strings));
        $this->assertSame(11, $strings['%s was removed.'][0]['line']);
        $this->assertCount(1, $this->generator->getSkipped(), 'a concatenation is reported, a variable passed on is not');
    }

    /**
     * Catches: a sentence an installer check or a form error builds with `Message::of('...')`, which no `translate()` call holds, being in no catalogue
     * and so shown in English on a translated installer.
     */
    public function testTheLiteralOfAMessageIsExtracted()
    {
        $code = <<<'PHP'
        <?php
        final class Checks {
            public function run(): array
            {
                // translators: the name of a folder
                $a = Message::of('The folder %s is not writable.', $name);
                $b = \Idno\Translation\Message::of("It's gone");
                $c = Message::of($variable);
                $d = Message::verbatim('Not extracted');
                return [$a, $b, $c, $d, Other::of('Not a message')];
            }
        }
        PHP;
        $this->generator->extractFromSource($code, 'Checks.php');
        $strings = $this->generator->getStrings();

        $this->assertSame(['The folder %s is not writable.', "It's gone"], array_keys($strings));
        $this->assertCount(1, $this->generator->getSkipped(), 'a message built from a variable is reported');
        $this->assertStringContainsString('the name of a folder', $this->generator->generatePot());
    }

    public function testAStringGivenToTheTranslationServiceIsExtracted()
    {
        $code = "<?php class Pages {\n    public function title(): string {\n        return \$this->translation->translate('Account settings');\n    }\n    public function other(string \$name): string {\n        return \$this->translation->translate(\$name) . \$this->translation->translate('Save', ['x']);\n    }\n}";
        $this->generator->extractFromSource($code, 'Pages.php');
        $strings = $this->generator->getStrings();

        $this->assertSame(['Account settings', 'Save'], array_keys($strings), 'a variable is not a string to translate');
        $this->assertSame(3, $strings['Account settings'][0]['line']);
    }

    public function testExtractBasicSingleQuotedString()
    {
        $code = '<?php $language->_(\'Hello World\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Hello World', $strings);
        $this->assertEquals('test.php', $strings['Hello World'][0]['file']);
    }

    public function testExtractBasicDoubleQuotedString()
    {
        $code = '<?php $language->_("Hello World"); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Hello World', $strings);
    }

    public function testExtractEscapedSingleQuotes()
    {
        $code = "<?php \$language->_('Don\\'t worry'); ?>";
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey("Don't worry", $strings);
    }

    public function testExtractEscapedDoubleQuotes()
    {
        $code = '<?php $language->_("She said \\"hello\\""); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('She said "hello"', $strings);
    }

    public function testExtractWithSubstitutions()
    {
        $code = '<?php $language->_(\'Hello %s\', [$name]); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Hello %s', $strings);
    }

    public function testExtractEscMethod()
    {
        $code = '<?php $language->esc_(\'Escaped string\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Escaped string', $strings);
    }

    public function testExtractFullCallChain()
    {
        $code = '<?php \Idno\Core\Idno::site()->language()->_(\'Full chain string\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Full chain string', $strings);
    }

    public function testExtractFullCallChainEsc()
    {
        $code = '<?php \Idno\Core\Idno::site()->language()->esc_(\'Escaped chain\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Escaped chain', $strings);
    }

    public function testExtractMultipleStringsInOneFile()
    {
        $code = '<?php
            $language->_(\'First string\');
            $language->_(\'Second string\');
            $language->esc_(\'Third string\');
        ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertCount(3, $strings);
        $this->assertArrayHasKey('First string', $strings);
        $this->assertArrayHasKey('Second string', $strings);
        $this->assertArrayHasKey('Third string', $strings);
    }

    public function testDeduplicateAcrossFiles()
    {
        $code1 = '<?php $language->_(\'Duplicate\'); ?>';
        $code2 = '<?php $language->_(\'Duplicate\'); ?>';

        $this->generator->extractFromSource($code1, 'file1.php');
        $this->generator->extractFromSource($code2, 'file2.php');

        $strings = $this->generator->getStrings();
        $this->assertCount(1, $strings);
        $this->assertArrayHasKey('Duplicate', $strings);
        $this->assertCount(2, $strings['Duplicate']);
        $this->assertEquals('file1.php', $strings['Duplicate'][0]['file']);
        $this->assertEquals('file2.php', $strings['Duplicate'][1]['file']);
    }

    public function testDoesNotExtractNonMethodCalls()
    {
        // A standalone function _() should not be extracted (only method calls ->_())
        $code = '<?php _(\'Not a method call\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertEmpty($strings);
    }

    public function testDoesNotExtractVariableArguments()
    {
        $code = '<?php $language->_($variable); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertEmpty($strings);
    }

    public function testDoesNotExtractFromComments()
    {
        $code = '<?php
            // $language->_(\'In a comment\');
            /* $language->_(\'In a block comment\'); */
        ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertEmpty($strings);
    }

    public function testDoesNotExtractWrongMethodName()
    {
        $code = '<?php $obj->gettext(\'Not extracted\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertEmpty($strings);
    }

    public function testLineNumberIsCorrect()
    {
        $code = "<?php\n\n\n\$language->_('Line four');\n";
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Line four', $strings);
        $this->assertEquals(4, $strings['Line four'][0]['line']);
    }

    public function testEmptySourceProducesNoStrings()
    {
        $this->generator->extractFromSource('', 'empty.php');
        $this->assertEmpty($this->generator->getStrings());
    }

    public function testNonPhpContentProducesNoStrings()
    {
        $code = '<html><body>Hello</body></html>';
        $this->generator->extractFromSource($code, 'test.html');
        $this->assertEmpty($this->generator->getStrings());
    }

    public function testReset()
    {
        $code = '<?php $language->_(\'string\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $this->assertNotEmpty($this->generator->getStrings());

        $this->generator->reset();
        $this->assertEmpty($this->generator->getStrings());
    }

    public function testGeneratePotFormat()
    {
        $code = '<?php $language->_(\'Test string\'); ?>';
        $this->generator->extractFromSource($code, './test.php');

        $pot = $this->generator->generatePot('testdomain');

        // Check header
        $this->assertStringContainsString('Project-Id-Version: testdomain', $pot);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $pot);
        $this->assertStringContainsString('MIME-Version: 1.0', $pot);

        // Check entry
        $this->assertStringContainsString('#: ./test.php:', $pot);
        $this->assertStringContainsString('msgid "Test string"', $pot);
        $this->assertStringContainsString('msgstr ""', $pot);
    }

    public function testGeneratePotEscapesQuotes()
    {
        $code = '<?php $language->_("String with \\"quotes\\""); ?>';
        $this->generator->extractFromSource($code, 'test.php');

        $pot = $this->generator->generatePot('test');

        $this->assertStringContainsString('msgid "String with \\"quotes\\""', $pot);
    }

    // A string with a line break is written one line per break, so a diff shows the line that changed
    public function testGeneratePotWritesAStringWithLineBreaksOnePerLine()
    {
        $code = '<?php $language->_("Line one\nLine two"); ?>';
        $this->generator->extractFromSource($code, 'test.php');

        $pot = $this->generator->generatePot('test');

        $this->assertStringContainsString("msgid \"\"\n\"Line one\\n\"\n\"Line two\"\nmsgstr \"\"", $pot);
        $this->assertSame('Line one' . "\n" . 'Line two', PoFile::parse($pot)->entries[0]->msgid);
    }

    // Catches: a fragment of a concatenation ('Hello ') reaching translators as a string the page never asks for, and a call nobody can see being skipped
    public function testAConcatenationIsNotExtractedAndTheCallIsReported()
    {
        $this->generator->extractFromSource("<?php\n\$a = \$l->_('Hello ' . \$name);\n\$b = \$l->_('con' . 'cat');\n\$c = \$l->translate(\$variable);\n\$d = \$l->_('Fine');\n\$e = \$l->_('Fine too', [1]);", 'a.php');
        $this->generator->extractFromTwigSource("{{ t('Twig ' ~ name) }}{{ t(label) }}{{ t('Twig fine') }}", 'b.twig');

        $this->assertSame(['Fine', 'Fine too', 'Twig fine'], array_keys($this->generator->getStrings()));
        $this->assertSame(['a.php:2', 'a.php:3', 'a.php:4', 'b.twig:1', 'b.twig:1'], array_map(static fn ($c) => $c['file'] . ':' . $c['line'], $this->generator->getSkipped()));
    }

    // Catches: a counted string translators never see (a plural call extracted as nothing, or as its singular alone), so every language shows English counts
    public function testAPluralCallIsExtractedWithItsPluralForm()
    {
        $this->generator->extractFromSource("<?php\n\$n = \$language->plural('%d comment', '%d comments', \$count);\n\$x = \$this->language()->plural(\$variable, 'x', 1);", 'a.php');
        $this->generator->extractFromTwigSource("{{ t_plural('%d star', \"%d stars\", stars) }}\n{{ t_plural(one, 'many', 2) }}{{ other.t_plural('a', 'b', 1) }}", 'b.twig');

        $entries = PoFile::parse($this->generator->generatePot('test'))->entries;

        $this->assertSame(['%d comment', '%d star'], array_map(static fn ($e) => $e->msgid, $entries));
        $this->assertSame(['%d comments', '%d stars'], array_map(static fn ($e) => $e->msgidPlural, $entries));
        $this->assertSame([['', ''], ['', '']], array_map(static fn ($e) => $e->translations, $entries), 'two empty forms to fill in');
        $this->assertSame(['a.php:2'], array_map(static fn ($r) => $r, $entries[0]->references));
    }

    // Catches: a note written for one sentence showing on the next one (a plural's %d described as "the name of a member"), in a template and in PHP
    public function testATranslatorsNoteCoversOnlyTheCallItSitsAbove()
    {
        $this->generator->extractFromTwigSource("{# translators: %s is a name #}\n{{ t('%s joined') }} {{ t('Other') }}\n{{ t_plural('%d member', '%d members', 3) }}", 'c.twig');
        $this->generator->extractFromSource("<?php\n// translators: %s is a name\n\$a = \$language->_('%s left'); \$b = \$language->_('Gone');", 'c.php');

        $entries = [];
        foreach (PoFile::parse($this->generator->generatePot('test'))->entries as $entry) {
            $entries[$entry->msgid] = $entry;
        }

        $this->assertSame(['%s is a name'], $entries['%s joined']->extractedComments);
        $this->assertSame([], $entries['%d member']->extractedComments);
        $this->assertSame([], $entries['Other']->extractedComments);
        $this->assertSame(['%s is a name'], $entries['%s left']->extractedComments);
        $this->assertSame([], $entries['Gone']->extractedComments);
    }

    // Catches: a translator guessing what `%s` stands for because the developer's note never reached the template
    public function testATranslatorsCommentReachesTheTemplate()
    {
        $this->generator->extractFromSource("<?php\n// translators: %s is the name of the person who liked it\n// and it is always a name\n\$a = \$language->_('%s liked this');\n\n\$b = \$language->_('No note here');\n/* translators: the label of a button */\n\$c = \$language->_('Go');", 'a.php');
        $this->generator->extractFromTwigSource("{# translators: shown on the button #}\n<button>{{ t('Send') }}</button>\n\n<p>{{ t('Away') }}</p>", 'b.twig');

        $entries = [];
        foreach (PoFile::parse($this->generator->generatePot('test'))->entries as $entry) {
            $entries[$entry->msgid] = $entry;
        }

        $this->assertSame(['%s is the name of the person who liked it', 'and it is always a name'], $entries['%s liked this']->extractedComments);
        $this->assertSame([], $entries['No note here']->extractedComments);
        $this->assertSame(['the label of a button'], $entries['Go']->extractedComments);
        $this->assertSame(['shown on the button'], $entries['Send']->extractedComments);
        $this->assertSame([], $entries['Away']->extractedComments);
        $this->assertSame(['php-format'], $entries['%s liked this']->flags, 'an editor checks the placeholders of a string that has them');
        $this->assertSame([], $entries['Go']->flags);
    }

    // Catches: every `build-lang` run rewriting every template (the date changes each minute) when no string changed
    public function testAnUnchangedTemplateKeepsItsDate()
    {
        $this->generator->extractFromSource("<?php \$l->_('One'); \$l->plural('%d two', '%d twos', 2);", 'a.php');
        $earlier = str_replace(PoFile::parse($this->generator->generatePot('test'))->headers['POT-Creation-Date'], '2020-01-02 03:04+0000', $this->generator->generatePot('test'));

        $same = $this->generator->generatePot('test', $earlier);
        $this->generator->extractFromSource("<?php \$l->_('Three');", 'b.php');
        $changed = $this->generator->generatePot('test', $earlier);

        $this->assertSame('2020-01-02 03:04+0000', PoFile::parse($same)->headers['POT-Creation-Date']);
        $this->assertNotSame('2020-01-02 03:04+0000', PoFile::parse($changed)->headers['POT-Creation-Date']);
    }

    public function testGeneratePotWithoutHeader()
    {
        $code = '<?php $language->_(\'Simple\'); ?>';
        $this->generator->extractFromSource($code, './test.php');

        $pot = $this->generator->generatePotWithoutHeader();

        $this->assertStringNotContainsString('Project-Id-Version', $pot);
        $this->assertStringContainsString('#: ./test.php:', $pot);
        $this->assertStringContainsString('msgid "Simple"', $pot);
        $this->assertStringContainsString('msgstr ""', $pot);
    }

    public function testExtractFromFile()
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pot_test_');
        file_put_contents($tmpFile, '<?php $language->_(\'From file\'); ?>');

        $this->generator->extractFromFile($tmpFile, dirname($tmpFile));
        $strings = $this->generator->getStrings();

        unlink($tmpFile);

        $this->assertArrayHasKey('From file', $strings);
    }

    public function testExtractFromDirectory()
    {
        $tmpDir = sys_get_temp_dir() . '/pot_test_' . uniqid();
        mkdir($tmpDir);
        file_put_contents($tmpDir . '/one.php', '<?php $language->_(\'String one\'); ?>');
        file_put_contents($tmpDir . '/two.php', '<?php $language->_(\'String two\'); ?>');
        file_put_contents($tmpDir . '/readme.txt', 'Not a PHP file');

        $this->generator->extractFromDirectory($tmpDir);
        $strings = $this->generator->getStrings();

        unlink($tmpDir . '/one.php');
        unlink($tmpDir . '/two.php');
        unlink($tmpDir . '/readme.txt');
        rmdir($tmpDir);

        $this->assertCount(2, $strings);
        $this->assertArrayHasKey('String one', $strings);
        $this->assertArrayHasKey('String two', $strings);
    }

    public function testExtractFromDirectoryRecursive()
    {
        $tmpDir = sys_get_temp_dir() . '/pot_test_' . uniqid();
        mkdir($tmpDir);
        mkdir($tmpDir . '/sub');
        file_put_contents($tmpDir . '/top.php', '<?php $language->_(\'Top level\'); ?>');
        file_put_contents($tmpDir . '/sub/nested.php', '<?php $language->_(\'Nested\'); ?>');

        $this->generator->extractFromDirectory($tmpDir);
        $strings = $this->generator->getStrings();

        unlink($tmpDir . '/top.php');
        unlink($tmpDir . '/sub/nested.php');
        rmdir($tmpDir . '/sub');
        rmdir($tmpDir);

        $this->assertCount(2, $strings);
        $this->assertArrayHasKey('Top level', $strings);
        $this->assertArrayHasKey('Nested', $strings);
    }

    public function testRelativePathInFileReferences()
    {
        $tmpDir = sys_get_temp_dir() . '/pot_test_' . uniqid();
        mkdir($tmpDir);
        file_put_contents($tmpDir . '/test.php', '<?php $language->_(\'Relative\'); ?>');

        $this->generator->extractFromFile($tmpDir . '/test.php', $tmpDir);
        $strings = $this->generator->getStrings();

        unlink($tmpDir . '/test.php');
        rmdir($tmpDir);

        $this->assertArrayHasKey('Relative', $strings);
        $this->assertEquals('./test.php', $strings['Relative'][0]['file']);
    }

    public function testHandlesRealWorldPattern()
    {
        // Actual pattern from the Idno codebase
        $code = '<?php
            \Idno\Core\Idno::site()->session()->addErrorMessage(
                \Idno\Core\Idno::site()->language()->_(
                    "Something went wrong."
                )
            );
        ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Something went wrong.', $strings);
    }

    public function testHandlesSprintfPatternWithMultipleArgs()
    {
        $code = '<?php
            \Idno\Core\Idno::site()->language()->_(
                "Plugin %s doesn\'t have a version",
                [get_class($this)]
            );
        ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey("Plugin %s doesn't have a version", $strings);
    }

    public function testHandlesTemplateContext()
    {
        // Pattern used in .tpl.php template files
        $code = '<?php echo \Idno\Core\Idno::site()->language()->_(\'Skip to main content\'); ?>';
        $this->generator->extractFromSource($code, 'template.tpl.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Skip to main content', $strings);
    }

    public function testHandlesAdjacentCalls()
    {
        $code = '<?php
            $a = $language->_(\'First\');
            $b = $language->_(\'Second\');
        ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertCount(2, $strings);
    }

    public function testStringWithBackslashes()
    {
        $code = '<?php $language->_(\'Path: C:\\\\Users\\\\test\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Path: C:\\Users\\test', $strings);
    }

    public function testStringWithHtmlContent()
    {
        $code = '<?php $language->_(\'Click <a href="url">here</a>\'); ?>';
        $this->generator->extractFromSource($code, 'test.php');
        $strings = $this->generator->getStrings();

        $this->assertArrayHasKey('Click <a href="url">here</a>', $strings);
    }

    public function testPotOutputIsDeterministic()
    {
        $code1 = '<?php $language->_(\'B string\'); ?>';
        $code2 = '<?php $language->_(\'A string\'); ?>';

        $this->generator->extractFromSource($code1, './b.php');
        $this->generator->extractFromSource($code2, './a.php');

        $pot1 = $this->generator->generatePot('test');

        $this->generator->reset();

        $this->generator->extractFromSource($code2, './a.php');
        $this->generator->extractFromSource($code1, './b.php');

        $pot2 = $this->generator->generatePot('test');

        // Both should produce the same output regardless of insertion order
        $this->assertEquals($pot1, $pot2);
    }

    public function testExtractFromMissingFile()
    {
        // Should not throw an exception
        $this->generator->extractFromFile('/nonexistent/file.php');
        $this->assertEmpty($this->generator->getStrings());
    }

    public function testExtractFromEmptyFile()
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pot_test_');
        file_put_contents($tmpFile, '');

        $this->generator->extractFromFile($tmpFile);
        unlink($tmpFile);

        $this->assertEmpty($this->generator->getStrings());
    }

    public function testTwigTranslationCallsAreExtracted(): void
    {
        $twig = "<p>{{ t('Hello World') }}</p>\n"
            . "{{ t_html(\"Posted by <a href=\\\"%s\\\">%s</a>\", [url, name]) }}\n"
            . "{{ t(\n    'Split over'\n    , [a]\n) }}\n"
            . "{{ t(variable) }} {{ t('con' ~ 'cat') }} {{ t(\"interp #{x} olated\") }}\n"
            . "{{ item.t('Method call') }} {{ 'Filtered'|t('x') }} {# {{ t('In a comment') }} #}\n"
            . "{{ other('Not a translation') }} {{ 'a string with t(\'Inside a string\')' }}\n"
            . "{% if x %}{{ t('Inside a tag') }}{% endif %}\n";

        $this->generator->extractFromTwigSource($twig, 'x.html.twig');
        $strings = $this->generator->getStrings();

        $this->assertSame(['Hello World', 'Posted by <a href="%s">%s</a>', 'Split over', 'Inside a tag'], array_keys($strings));
        $this->assertSame(1, $strings['Hello World'][0]['line']);
        $this->assertSame(4, $strings['Split over'][0]['line'], 'the line of the string');
        $this->assertSame('x.html.twig', $strings['Hello World'][0]['file']);
    }

    public function testATwigFileThatIsNotATemplateAddsNothing(): void
    {
        $this->generator->extractFromTwigSource("{{ t('Broken", 'broken.html.twig');

        $this->assertSame([], $this->generator->getStrings());
    }

    public function testTwigFilesAreReadFromADirectoryAndTheirReferencesAreRelative(): void
    {
        $directory = sys_get_temp_dir() . '/pot_test_' . uniqid();
        mkdir($directory . '/sub', 0777, true);
        file_put_contents($directory . '/sub/page.html.twig', "{{ t('From twig') }}");
        file_put_contents($directory . '/page.tpl.php', '<?php $this->_(\'From php\'); ?>');
        file_put_contents($directory . '/mail.txt.twig', "{{ t_html('From text twig') }}");

        $this->generator->extractFromDirectory($directory);
        $strings = $this->generator->getStrings();

        unlink($directory . '/sub/page.html.twig');
        unlink($directory . '/page.tpl.php');
        unlink($directory . '/mail.txt.twig');
        rmdir($directory . '/sub');
        rmdir($directory);

        $this->assertSame(['From text twig', 'From php', 'From twig'], array_keys($strings));
        $this->assertSame('./sub/page.html.twig', $strings['From twig'][0]['file']);
    }
}
