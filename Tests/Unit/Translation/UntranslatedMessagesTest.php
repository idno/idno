<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use PHPUnit\Framework\TestCase;

/**
 * The messages and form errors a page leaves for a reader go through translation, so that a site set to another language does not
 * show a confirmation or an error in English. The guard reads the PHP of the site's pages (`Idno/Http/`, `Idno/Install/`, a
 * bundled plugin's `Http/` and `Service/`) and, everywhere in the core and the bundled plugins,
 * the legacy session's `addMessage()`, `addErrorMessage()` and `addMessageAtStart()`, and reports a message that starts with English: a call of
 * `add`, `addError` or `addAtStart` on the site's message list (`$messages`), or of the session's three, whose first argument is a string
 * literal, the start of a concatenation, a `sprintf()` format or a string with a variable in it. It also reports a page's code that translates a bare
 * variable (`translate($text)`) when the variable is not a parameter marked `#[TranslatedText]`: that mark is what makes `build-lang` read the
 * literals the helper's callers give, so a helper or a variable that is not marked puts English in no catalogue. A message built from a call
 * (`$t->translate('...')`) is a translated one and is not reported. What is allowed is listed in `fixtures/untranslated-messages-allowlist.php`.
 */
final class UntranslatedMessagesTest extends TestCase
{
    /** The methods of a message list (`SessionMessages`) that take the text of a message: the receiver is the site's `$messages`. */
    private const LIST_CALLS = ['add', 'adderror', 'addatstart'];

    /** The methods of the legacy session that take the text of a message (any receiver). */
    private const SESSION_CALLS = ['addmessage', 'adderrormessage', 'addmessageatstart'];

    private const MESSAGE_CALLS = [...self::LIST_CALLS, ...self::SESSION_CALLS];

    /** The calls that translate the text they are given. */
    private const TRANSLATING_CALLS = ['translate', '_', 'esc_', 'plural'];

    /**
     * Finds the calls of the message methods whose first argument starts with a string literal.
     *
     * @param list<string>|null $calls the lower-case names of the methods to look for
     * @return list<string> "file:line name(literal)" for each call whose first argument starts with a string literal: it is the whole argument, the
     *     start of a concatenation or of a sprintf(), or a string with a variable in it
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
            // `add()` and its two siblings are the methods of many objects: only the site's message list is meant
            if (in_array(strtolower($token[1]), self::LIST_CALLS, true)) {
                $receiver = self::neighbour($tokens, $before[2], -1);
                if ($receiver === null || !(($receiver[0] === T_STRING || $receiver[0] === T_VARIABLE) && ltrim($receiver[1], '$') === 'messages')) {
                    continue;
                }
            }
            $open = self::neighbour($tokens, $i, 1);
            if ($open === null || $open[1] !== '(') {
                continue;
            }
            $argument = self::neighbour($tokens, $open[2], 1);
            // sprintf('...') and vsprintf('...'): the format is the message
            if ($argument !== null && $argument[0] === T_STRING && in_array(strtolower($argument[1]), ['sprintf', 'vsprintf'], true)) {
                $format = self::neighbour($tokens, $argument[2], 1);
                $argument = $format !== null && $format[1] === '(' ? self::neighbour($tokens, $format[2], 1) : null;
            }
            if ($argument === null) {
                continue;
            }
            if ($argument[1] === '"') {
                // an interpolated string starts with the quote; its text is the first piece
                $first = self::neighbour($tokens, $argument[2], 1);
                if ($first !== null && $first[0] === T_ENCAPSED_AND_WHITESPACE) {
                    $found[] = $file . ':' . $token[2] . ' ' . $token[1] . '("' . $first[1] . '")';
                }
                continue;
            }
            if ($argument[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $after = self::neighbour($tokens, $argument[2], 1);
            if ($after !== null && in_array($after[1], [',', ')', '.'], true)) {
                $found[] = $file . ':' . $token[2] . ' ' . $token[1] . '(' . $argument[1] . ')';
            }
        }

        return $found;
    }

    /**
     * A call that translates a bare variable (`$this->translation->translate($text)`), the variable not being a parameter marked `#[TranslatedText]`:
     * the English that reaches it is in no catalogue, because `build-lang` reads only a literal and the calls of marked helpers.
     *
     * @return list<string> "file:line name($variable)"
     */
    public static function variableTextsIn(string $source, string $file = 'source'): array
    {
        $found = [];
        $tokens = token_get_all($source);
        $count = count($tokens);
        $depth = 0;
        /** @var list<array{depth: int, marked: array<string, bool>}> $functions the functions whose body is being read, with their parameters */
        $functions = [];
        $pending = null;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_FUNCTION) {
                $open = self::neighbour($tokens, $i, 1);
                if ($open !== null && $open[1] === '&') {
                    $open = self::neighbour($tokens, $open[2], 1);
                }
                if ($open !== null && $open[0] === T_STRING) {
                    $open = self::neighbour($tokens, $open[2], 1);
                }
                if ($open !== null && $open[1] === '(') {
                    $pending = self::parameters($tokens, $open[2]);
                }
                continue;
            }
            if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($pending !== null && $text === '{') {
                    $functions[] = ['depth' => $depth, 'marked' => $pending];
                    $pending = null;
                }
                continue;
            }
            if ($text === ';' && $pending !== null) {
                $pending = null; // an abstract method or an interface's: no body
            }
            if ($text === '}') {
                if ($functions !== [] && $functions[array_key_last($functions)]['depth'] === $depth) {
                    array_pop($functions);
                }
                $depth--;
                continue;
            }
            if (!is_array($token) || $token[0] !== T_STRING || !in_array(strtolower($token[1]), self::TRANSLATING_CALLS, true)) {
                continue;
            }
            $before = self::neighbour($tokens, $i, -1);
            $open = self::neighbour($tokens, $i, 1);
            if ($before === null || !in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) || $open === null || $open[1] !== '(') {
                continue;
            }
            $argument = self::neighbour($tokens, $open[2], 1);
            $after = $argument === null ? null : self::neighbour($tokens, $argument[2], 1);
            if ($argument === null || $argument[0] !== T_VARIABLE || $after === null || !in_array($after[1], [',', ')'], true)) {
                continue;
            }
            $marked = $functions === [] ? [] : $functions[array_key_last($functions)]['marked'];
            if (!($marked[$argument[1]] ?? false)) {
                $found[] = $file . ':' . $token[2] . ' ' . $token[1] . '(' . $argument[1] . ')';
            }
        }

        return $found;
    }

    /**
     * Reads the parameter list that starts at a token.
     *
     * @param array<int, mixed> $tokens The tokens of the source, as `token_get_all()` gives them.
     * @return array<string, bool> the parameters of the function whose `(` is at `$open`, each with whether it is marked `#[TranslatedText]`
     */
    private static function parameters(array $tokens, int $open): array
    {
        $parameters = [];
        $depth = 0;
        $marked = false;
        $name = null;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            if (in_array($text, ['(', '[', '#['], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']'], true)) {
                $depth--;
            }
            if ($depth === 0 || ($text === ',' && $depth === 1)) {
                if ($name !== null) {
                    $parameters[$name] = $marked;
                }
                $marked = false;
                $name = null;
                if ($depth === 0) {
                    break;
                }
                continue;
            }
            if (is_array($token) && $token[0] === T_VARIABLE && $name === null) {
                $name = $token[1];
            } elseif (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && preg_match('~(^|\\\\)TranslatedText$~', $token[1]) === 1 && $name === null) {
                $marked = true;
            }
        }

        return $parameters;
    }

    /**
     * Finds the token before or after one, skipping whitespace and comments.
     *
     * @param array<int, mixed> $tokens The tokens of the source, as `token_get_all()` gives them.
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
            "source:10 add('Saved ')",
            "source:12 add('Saved.')",
            "source:18 add('Saved %s')",
        ], self::literalsIn($source));
    }

    /**
     * Catches: a guard that sees only a message that is a lone literal, so a message that begins with English (a concatenation, a
     * sprintf, a string with a variable in it) or is left at the start of the next page passes, and a list that is not the messages is
     * mistaken for them.
     */
    public function testAMessageThatStartsWithEnglishIsFound(): void
    {
        $source = <<<'PHP'
<?php
$this->messages->add('Saved ' . $name);
$this->messages->addError(sprintf('Could not save %s', $name));
$this->messages->add("Hello $name");
$this->messages->addAtStart('Heads up' . $x, 'alert-info');
Idno::site()->session()->addMessageAtStart('First');
$session->addErrorMessage('Failed: ' . $why);
$this->messages->add($this->translation->translate('Saved ' . $name));
$this->messages->add($prefix . 'Saved');
$this->messages->add(vsprintf($format, $values));
$items->add('item');
$this->headers->add('X-Thing');
$collection->addError('not a message list');
PHP;

        $this->assertSame([
            "source:2 add('Saved ')",
            "source:3 addError('Could not save %s')",
            'source:4 add("Hello ")',
            "source:5 addAtStart('Heads up')",
            "source:6 addMessageAtStart('First')",
            "source:7 addErrorMessage('Failed: ')",
        ], self::literalsIn($source));
    }

    /**
     * Catches: a helper that translates a text it is given, and is not marked `#[TranslatedText]`, so that the English literals its callers
     * pass are in no catalogue; and a text kept in a variable for `translate()`.
     */
    public function testAHelperThatTranslatesAParameterMustBeMarked(): void
    {
        $source = <<<'PHP'
<?php
final class Pages {
    private function say(string $text, array $subs = []): string
    {
        return $this->translation->translate($text, $subs);
    }

    private function marked(#[TranslatedText] string $text, #[\Idno\Translation\TranslatedText] string $other, string $plain): string
    {
        return $this->translation->translate($text) . $this->translation->translate($other) . $this->translation->plural($plain, 'x', 2);
    }

    public function page(): void
    {
        $title = 'Recover';
        $this->translation->translate($title);
        $this->translation->translate('A literal');
        $this->translation->translate($this->property);
        $this->translation->translate(
            $title,
        );
    }
}
PHP;

        $this->assertSame([
            'source:5 translate($text)',
            'source:10 plural($plain)',
            'source:16 translate($title)',
            'source:19 translate($title)',
        ], self::variableTextsIn($source));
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
            $source = (string) file_get_contents($path);
            $lines = self::literalsIn($source, $relative, $calls);
            if ($calls === self::MESSAGE_CALLS) {
                // a page's own code: its helpers that translate a text they are given are marked, so that `build-lang` finds the English
                $lines = [...$lines, ...self::variableTextsIn($source, $relative)];
            }
            foreach ($lines as $line) {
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
        $this->assertSame([], $untranslated, 'a message written as plain text, or a text translated from a variable that is not a `#[TranslatedText]` parameter (translate it, mark the helper, or add an entry to untranslated-messages-allowlist.php)');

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
     * The PHP files of the core and the bundled plugins that are searched, with the calls to look for in each.
     *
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
                if (str_contains($relative, '/Tests/') || str_ends_with($relative, '.tpl.php')) {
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
