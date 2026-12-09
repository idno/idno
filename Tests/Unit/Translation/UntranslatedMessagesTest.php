<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use PHPUnit\Framework\TestCase;

/**
 * The messages and form errors a page leaves for a reader go through translation, so that a site set to another language does not
 * show a confirmation or an error in English. The guard reads the PHP of the site's pages (`Idno/Http/`, `Idno/Install/`, a
 * bundled plugin's `Http/` and `Service/`; StandardSiteSync is another party's) and, everywhere in the core and the bundled plugins,
 * the legacy session's `addMessage()` and `addErrorMessage()`, and reports a call of `add`, `addError`, `addAtStart`,
 * `addMessage` or `addErrorMessage` whose first argument is a plain string literal. A message built from a call (`$t->translate(...)`)
 * or from a variable is not seen: the guard finds the one mistake that is easy to make and easy to miss. What is allowed is listed
 * in `fixtures/untranslated-messages-allowlist.php`.
 */
final class UntranslatedMessagesTest extends TestCase
{
    private const MESSAGE_CALLS = ['add', 'adderror', 'addatstart', 'addmessage', 'adderrormessage'];

    private const SESSION_CALLS = ['addmessage', 'adderrormessage'];

    /**
     * @param list<string>|null $calls the lower-case names of the methods to look for
     * @return list<string> "file:line name(literal)" for each call whose first argument is a string literal and nothing else
     */
    public static function literalsIn(string $source, string $file = 'source', ?array $calls = null): array
    {
        $calls ??= self::MESSAGE_CALLS;
        $found = [];
        $tokens = token_get_all($source);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || !in_array(strtolower($token[1]), $calls, true)) {
                continue;
            }
            // a method of an object or a static one: not a function of that name, not a declaration
            $before = self::neighbour($tokens, $i, -1);
            if ($before === null || !in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                continue;
            }
            $open = self::neighbour($tokens, $i, 1);
            if ($open === null || $open[1] !== '(') {
                continue;
            }
            $argument = self::neighbour($tokens, $open[2], 1);
            if ($argument === null || $argument[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $after = self::neighbour($tokens, $argument[2], 1);
            if ($after !== null && ($after[1] === ',' || $after[1] === ')')) {
                $found[] = $file . ':' . $token[2] . ' ' . $token[1] . '(' . $argument[1] . ')';
            }
        }

        return $found;
    }

    /**
     * @param array<int, mixed> $tokens
     * @return array{0: int|string, 1: string, 2: int}|null the nearest token that is not whitespace or a comment, and its index
     */
    private static function neighbour(array $tokens, int $index, int $step): ?array
    {
        for ($i = $index + $step; isset($tokens[$i]); $i += $step) {
            $t = $tokens[$i];
            if (is_array($t)) {
                if (in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                return [$t[0], $t[1], $i];
            }

            return [$t, $t, $i];
        }

        return null;
    }

    /**
     * Catches: a guard that finds nothing, so that a confirmation written in English passes.
     */
    public function testALiteralMessageIsFound(): void
    {
        $source = <<<'PHP'
<?php
$this->messages->add('Saved.');
$this->messages->addError("It failed", );
$messages?->addAtStart('Heads up', 'alert-info');
Idno::site()->session()->addMessage("Your selected category wasn't found.");
$session->addErrorMessage(
    'On its own line'
);
$this->messages->add($this->translation->translate('Saved.'));
$this->messages->add('Saved ' . $name);
$this->messages->add($message);
$this->messages->add('Saved.' . $suffix);
$this->logger->error('A log line');
// $this->messages->add('in a comment');
$a = "->add('in a string')";
add('a function of that name');
function addError('a declaration') {}
$this->messages->add(sprintf('Saved %s', $name));
PHP;

        $this->assertSame([
            "source:2 add('Saved.')",
            'source:3 addError("It failed")',
            "source:4 addAtStart('Heads up')",
            'source:5 addMessage("Your selected category wasn\'t found.")',
            "source:6 addErrorMessage('On its own line')",
        ], self::literalsIn($source));
    }

    /**
     * Catches: a confirmation or an error shown in English on a translated site.
     */
    public function testEveryMessageAPageShowsIsTranslatable(): void
    {
        $root = dirname(__DIR__, 3);
        /** @var array<string, array<string, string>> $allowed */
        $allowed = require __DIR__ . '/fixtures/untranslated-messages-allowlist.php';

        $found = [];
        $scanned = 0;
        foreach (self::sources($root) as $relative => [$path, $calls]) {
            $scanned++;
            foreach (self::literalsIn((string) file_get_contents($path), $relative, $calls) as $line) {
                $found[$relative][preg_replace('/^\S+ \w+\((.*)\)$/s', '$1', $line)] = $line;
            }
        }
        $this->assertGreaterThan(100, $scanned, 'the scan found the application');

        $untranslated = [];
        foreach ($found as $file => $messages) {
            foreach ($messages as $message => $line) {
                if (!isset($allowed[$file][$message])) {
                    $untranslated[] = $line;
                }
            }
        }
        $this->assertSame([], $untranslated, 'a message written as plain text (translate it, or add an entry to untranslated-messages-allowlist.php)');

        $stale = [];
        foreach ($allowed as $file => $messages) {
            foreach ($messages as $message => $reason) {
                $this->assertNotSame('', trim($reason), $file . ': an allowed message needs its reason');
                if (!isset($found[$file][$message])) {
                    $stale[] = $file . ': ' . $message;
                }
            }
        }
        $this->assertSame([], $stale, 'an entry of untranslated-messages-allowlist.php that matches nothing');
    }

    /**
     * @return \Generator<string, array{0: string, 1: list<string>}> relative path => (full path, the calls to look for in it)
     */
    private static function sources(string $root): \Generator
    {
        foreach (['Idno', 'IdnoPlugins'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if (str_contains($relative, 'IdnoPlugins/StandardSiteSync/') || str_contains($relative, '/Tests/') || str_ends_with($relative, '.tpl.php')) {
                    continue;
                }
                // the pages of the site: every message call; anywhere else, the legacy session's own two
                $ofAPage = str_starts_with($relative, 'Idno/Http/') || str_starts_with($relative, 'Idno/Install/')
                    || preg_match('#^IdnoPlugins/[^/]+/(Http|Service)/#', $relative) === 1;
                yield $relative => [$file->getPathname(), $ofAPage ? self::MESSAGE_CALLS : self::SESSION_CALLS];
            }
        }
    }
}
