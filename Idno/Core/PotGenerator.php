<?php

namespace Idno\Core;

use Idno\Translation\PoEntry;
use Idno\Translation\PoFile;
use Idno\Translation\PrintfFormat;

/**
 * Reads PHP and Twig files, collects the text that is shown to people, and writes it as a gettext .pot (Portable Object
 * Template) file that translators copy into a `.po` file for their language. The `build-lang` console command uses it.
 *
 * Typical use: call `extractFromDirectory()` for a plugin or for core, then `generatePot('idno')` and write the string it
 * returns to `languages/idno.pot`. A call whose text is not one string literal cannot be extracted and is listed by
 * `getSkipped()`.
 *
 * Uses PHP's built-in token_get_all() for reliable parsing, looking
 * for ->_(), ->esc_(), ->translate() and ->plural() method calls used by the Idno i18n system, for the
 * `$title` and `$category_title` of a class that extends a ContentType (the
 * base class translates them when it is asked for them, so no call names
 * them), the literals that a call of a method gives for a parameter marked
 * `#[TranslatedText]` (a helper that translates the text it is given), the
 * literal of a `Message::of('...')` (a sentence whose language is chosen where
 * it is shown), and,
 * in Twig templates (.twig files), Twig's own lexer, looking for the
 * t(), t_html(), t_format() and t_plural() functions.
 *
 * It needs nothing but PHP and the Twig library: no gettext extension and no external tool.
 */
class PotGenerator
{

    /**
     * Extracted strings: msgid => array of {file, line} references.
     * @var array<string, array<array{file: string, line: int}>>
     */
    private array $strings = [];

    /**
     * What each extracted string also has, under the same key: its plural source and the translator's notes written above its call.
     * @var array<string, array{id: string, plural: ?string, notes: list<string>}>
     */
    private array $details = [];

    /**
     * Calls whose first argument is not one string literal (a variable, a concatenation): nothing can be extracted from them.
     * @var list<array{file: string, line: int}>
     */
    private array $skipped = [];

    /** @var array<int, true> the translators' notes of the file being read that a call has already taken: a note covers one call */
    private array $usedNotes = [];

    /**
     * Method names to extract translations from.
     * @var string[]
     */
    private array $methodNames = ['_', 'esc_', 'translate', 'plural'];

    /**
     * Extract translatable strings from a single PHP file (or a Twig one, by its `.twig` extension).
     *
     * Tokenizes the file and scans for the pattern:
     *   -> _( 'string' ), -> esc_( 'string' ) or -> translate( 'string' )
     *
     * @param string $filePath Absolute path to the PHP file
     * @param string $basePath Base path to compute relative file references
     */
    public function extractFromFile(string $filePath, string $basePath = ''): void
    {
        $code = @file_get_contents($filePath);
        if ($code === false || $code === '') {
            return;
        }

        $relativePath = $filePath;
        if (!empty($basePath)) {
            $basePath = rtrim($basePath, '/') . '/';
            if (str_starts_with($filePath, $basePath)) {
                $relativePath = './' . substr($filePath, strlen($basePath));
            }
        }

        if (str_ends_with($filePath, '.twig')) {
            $this->extractFromTwigSource($code, $relativePath);

            return;
        }

        $this->extractFromSource($code, $relativePath);
    }

    /**
     * Extract translatable strings from PHP source code.
     *
     * @param string $source PHP source code
     * @param string $fileReference File path to use in #: references
     */
    public function extractFromSource(string $source, string $fileReference = 'unknown'): void
    {
        $this->usedNotes = [];
        try {
            $tokens = token_get_all($source);
        } catch (\ParseError $e) {
            return;
        }

        $count = count($tokens);
        $i = 0;
        $notes = $this->phpNotes($tokens);
        $marked = $this->markedHelpers($tokens)['parameters'];

        while ($i < $count) {
            $token = $tokens[$i];

            // Look for T_OBJECT_OPERATOR (->)
            if (is_array($token) && $token[0] === T_OBJECT_OPERATOR) {
                $nextIdx = $this->skipWhitespace($tokens, $i + 1, $count);
                if ($nextIdx === null) {
                    $i++;
                    continue;
                }

                $nextToken = $tokens[$nextIdx];

                // Check if it's a method name we're interested in (_, esc_ or translate)
                if (is_array($nextToken) && $nextToken[0] === T_STRING
                    && in_array($nextToken[1], $this->methodNames, true)) {

                    $parenIdx = $this->skipWhitespace($tokens, $nextIdx + 1, $count);
                    if ($parenIdx === null) {
                        $i++;
                        continue;
                    }

                    // Check for opening parenthesis
                    if (is_string($tokens[$parenIdx]) && $tokens[$parenIdx] === '(') {
                        $stringIdx = $this->skipWhitespace($tokens, $parenIdx + 1, $count);
                        if ($stringIdx === null) {
                            $i++;
                            continue;
                        }

                        $stringToken = $tokens[$stringIdx];

                        // The first argument is one constant string: the literal is the whole argument, not the start of a concatenation
                        $afterString = is_array($stringToken) && $stringToken[0] === T_CONSTANT_ENCAPSED_STRING ? $this->skipWhitespace($tokens, $stringIdx + 1, $count) : null;
                        if ($afterString === null || !in_array($tokens[$afterString], [',', ')'], true)) {
                            // a marked helper's own call passes its marked parameter on: its callers' literals are extracted instead
                            if (!is_array($stringToken) || $stringToken[0] !== T_VARIABLE || !isset($marked[$stringToken[1]])) {
                                $this->skipped[] = ['file' => $fileReference, 'line' => $nextToken[2]];
                            }
                        } else {
                            $rawString = $stringToken[1];
                            $line = $stringToken[2];
                            $decoded = $this->decodePhpString($rawString);
                            $plural = null;
                            if ($nextToken[1] === 'plural') {
                                $plural = $this->pluralArgument($tokens, $stringIdx, $count);
                                if ($plural === null) {
                                    $decoded = null;
                                    $this->skipped[] = ['file' => $fileReference, 'line' => $nextToken[2]];
                                }
                            }

                            if ($decoded !== null) {
                                $this->addString($decoded, $fileReference, $line, $plural, $this->notesFor($notes, $nextToken[2], $nextIdx));
                            }
                        }
                    }
                }
            }

            $i++;
        }

        $this->extractContentTypeTitles($tokens, $fileReference);
        $this->extractMarkedHelpers($tokens, $fileReference, $notes);
        $this->extractMessages($tokens, $fileReference, $notes);
    }

    /**
     * The first argument of each `Message::of(...)` (`Idno\Translation\Message`, however the class is named): a sentence built where the
     * reader's language is not known, which whoever shows it translates. A first argument that is not one string literal is reported as skipped.
     *
     * @param array $tokens The file's tokens
     * @param string $fileReference File path to use in #: references
     * @param array $notes The file's translators' notes
     */
    private function extractMessages(array $tokens, string $fileReference, array $notes): void
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || !preg_match('~(^|\\\\)Message$~', $token[1])) {
                continue;
            }
            $colons = $this->skipWhitespace($tokens, $i + 1, $count);
            $name = $colons === null ? null : $this->skipWhitespace($tokens, $colons + 1, $count);
            $open = $name === null ? null : $this->skipWhitespace($tokens, $name + 1, $count);
            if ($colons === null || $name === null || $open === null || !is_array($tokens[$colons]) || $tokens[$colons][0] !== T_DOUBLE_COLON
                || !is_array($tokens[$name]) || strtolower($tokens[$name][1]) !== 'of' || $tokens[$open] !== '(') {
                continue;
            }
            $first = $this->skipWhitespace($tokens, $open + 1, $count);
            $after = $first !== null && is_array($tokens[$first]) && $tokens[$first][0] === T_CONSTANT_ENCAPSED_STRING ? $this->skipWhitespace($tokens, $first + 1, $count) : null;
            if ($after === null || !in_array($tokens[$after], [',', ')'], true)) {
                $this->skipped[] = ['file' => $fileReference, 'line' => $token[2]];
                continue;
            }
            $decoded = $this->decodePhpString($tokens[$first][1]);
            if ($decoded !== null) {
                $this->addString($decoded, $fileReference, $tokens[$first][2], null, $this->notesFor($notes, $token[2], $i));
            }
        }
    }

    /**
     * A method with a parameter marked `#[TranslatedText]` (`Idno\Translation\TranslatedText`) translates that parameter itself, so the
     * literal a call of it gives for the parameter is a translatable string: extract it, from the calls in the same file as the method.
     * A call that passes a variable on (a helper that calls another) is left; any other argument that is not one string literal is reported
     * as skipped, as for `translate()`.
     *
     * @param array $tokens The file's tokens
     * @param string $fileReference File path to use in #: references
     * @param array $notes The file's translators' notes
     */
    private function extractMarkedHelpers(array $tokens, string $fileReference, array $notes): void
    {
        $count = count($tokens);
        $helpers = $this->markedHelpers($tokens)['helpers'];
        if ($helpers === []) {
            return;
        }

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || !isset($helpers[strtolower($tokens[$i][1])])) {
                continue;
            }
            $before = $this->previousToken($tokens, $i);
            if ($before === null || !is_array($tokens[$before]) || !in_array($tokens[$before][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                continue;
            }
            $open = $this->skipWhitespace($tokens, $i + 1, $count);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            // The tokens of the marked argument
            $position = 0;
            $depth = 0;
            $argument = [];
            for ($j = $open; $j < $count; $j++) {
                $token = $tokens[$j];
                $text = is_array($token) ? $token[1] : $token;
                if (in_array($text, ['(', '[', '#['], true)) {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif (in_array($text, [')', ']'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($text === ',' && $depth === 1) {
                    $position++;
                    continue;
                }
                if ($position === $helpers[strtolower($tokens[$i][1])] && !(is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                    $argument[] = $token;
                }
            }
            if (count($argument) === 1 && is_array($argument[0]) && $argument[0][0] === T_VARIABLE) {
                continue;
            }
            $decoded = count($argument) === 1 && is_array($argument[0]) && $argument[0][0] === T_CONSTANT_ENCAPSED_STRING ? $this->decodePhpString($argument[0][1]) : null;
            if ($decoded === null) {
                $this->skipped[] = ['file' => $fileReference, 'line' => $tokens[$i][2]];
                continue;
            }
            $this->addString($decoded, $fileReference, $argument[0][2], null, $this->notesFor($notes, $tokens[$i][2], $i));
        }
    }

    /**
     * The methods of a file with a parameter marked `#[TranslatedText]`: each method's name (lower case) with the position of that parameter, and the
     * names of the marked parameters (a `translate($text)` call on one of them is the helper's own, not a string that cannot be extracted).
     *
     * @param array $tokens The file's tokens
     * @return array{helpers: array<string, int>, parameters: array<string, true>} `helpers` maps each marked method's lower-case name to the position of its marked
     *     parameter; `parameters` holds the names of the marked parameters as keys
     */
    private function markedHelpers(array $tokens): array
    {
        $count = count($tokens);
        $helpers = [];
        $parameters = [];
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $name = $this->skipWhitespace($tokens, $i + 1, $count);
            if ($name !== null && $tokens[$name] === '&') {
                $name = $this->skipWhitespace($tokens, $name + 1, $count);
            }
            $open = $name === null ? null : $this->skipWhitespace($tokens, $name + 1, $count);
            if ($name === null || $open === null || !is_array($tokens[$name]) || $tokens[$name][0] !== T_STRING || $tokens[$open] !== '(') {
                continue;
            }
            $position = 0;
            $depth = 0;
            $marked = false;
            for ($j = $open; $j < $count; $j++) {
                $token = $tokens[$j];
                $text = is_array($token) ? $token[1] : $token;
                if (in_array($text, ['(', '[', '#['], true)) {
                    $depth++;
                } elseif (in_array($text, [')', ']'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($text === ',' && $depth === 1) {
                    $position++;
                    $marked = false;
                } elseif (is_array($token) && $token[0] === T_VARIABLE && $depth === 1 && $marked) {
                    $parameters[$token[1]] = true;
                    $marked = false;
                } elseif (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && $depth === 2
                    && preg_match('~(^|\\\\)TranslatedText$~', $token[1]) === 1) {
                    $before = $this->previousToken($tokens, $j);
                    if ($before !== null && is_array($tokens[$before]) && $tokens[$before][0] === T_ATTRIBUTE) {
                        $helpers[strtolower($tokens[$name][1])] = $position;
                        $marked = true;
                    }
                }
            }
        }

        return ['helpers' => $helpers, 'parameters' => $parameters];
    }

    /**
     * The index of the nearest token before `$index` that is not whitespace or a comment, or null.
     *
     * @param array $tokens The file's tokens
     * @param int $index The index of the token to look back from
     * @return int|null The index of that earlier token; null when there is none
     */
    private function previousToken(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * The `$title` and `$category_title` properties of a class that extends a content type are translated at run time by
     * `ContentType::getTitle()` and `getCategoryTitle()`, so no `->_()` call holds the string: read the literal in the
     * property's declaration (`public $title = 'Event';`) when the file declares a class that extends `ContentType`.
     *
     * @param array $tokens The file's tokens
     * @param string $fileReference File path to use in #: references
     */
    private function extractContentTypeTitles(array $tokens, string $fileReference): void
    {
        $count = count($tokens);
        $extendsContentType = false;
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_EXTENDS) {
                continue;
            }
            $next = $this->skipWhitespace($tokens, $i + 1, $count);
            if ($next !== null && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && preg_match('~(^|\\\\)ContentType$~', $tokens[$next][1]) === 1) {
                $extendsContentType = true;
                break;
            }
        }
        if (!$extendsContentType) {
            return;
        }

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || !in_array($tokens[$i][1], ['$title', '$category_title'], true)) {
                continue;
            }
            if (!$this->isPropertyDeclaration($tokens, $i)) {
                continue;
            }
            $equals = $this->skipWhitespace($tokens, $i + 1, $count);
            $string = $equals === null ? null : $this->skipWhitespace($tokens, $equals + 1, $count);
            if ($equals === null || $string === null || $tokens[$equals] !== '=' || !is_array($tokens[$string]) || $tokens[$string][0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            // A concatenation (`'a' . self::SUFFIX`) is not one string that can be translated
            $after = $this->skipWhitespace($tokens, $string + 1, $count);
            if ($after === null || !in_array($tokens[$after], [';', ','], true)) {
                continue;
            }
            $decoded = $this->decodePhpString($tokens[$string][1]);
            if ($decoded !== null) {
                $this->addString($decoded, $fileReference, $tokens[$string][2]);
            }
        }
    }

    /**
     * Extract translatable strings from a Twig template: the first argument of `t(`, `t_html(` and `t_format(` when it is a string
     * literal (a variable, a concatenation or an interpolated string is not a string that can be translated, and is left out).
     * The template is read by Twig's lexer, so a call split over lines, a comment or a string that only looks like a call
     * is told apart; a template the lexer cannot read adds nothing.
     *
     * @param string $source Twig source
     * @param string $fileReference File path to use in #: references
     */
    public function extractFromTwigSource(string $source, string $fileReference = 'unknown'): void
    {
        $this->usedNotes = [];
        try {
            $stream = (new \Twig\Environment(new \Twig\Loader\ArrayLoader()))->tokenize(new \Twig\Source($source, $fileReference));
            $tokens = [];
            while (!$stream->isEOF()) {
                $tokens[] = $stream->next();
            }
        } catch (\Twig\Error\SyntaxError $e) {
            return;
        }

        // Twig's lexer calls `(` and `|` operators and `)` and `,` punctuation, and may change that: either type counts
        $is = static fn (\Twig\Token $token, string|array $values): bool => $token->test(\Twig\Token::PUNCTUATION_TYPE, $values) || $token->test(\Twig\Token::OPERATOR_TYPE, $values);

        $notes = $this->twigNotes($source);
        $count = count($tokens);
        for ($i = 0; $i + 3 < $count; $i++) {
            $name = $tokens[$i];
            if (!$name->test(\Twig\Token::NAME_TYPE) || !in_array($name->getValue(), ['t', 't_html', 't_format', 't_plural'], true)) {
                continue;
            }
            // `object.t(...)` and `x|t(...)` call something else
            if ($i > 0 && $is($tokens[$i - 1], ['.', '|'])) {
                continue;
            }
            if (!$is($tokens[$i + 1], '(')) {
                continue;
            }
            if (!$tokens[$i + 2]->test(\Twig\Token::STRING_TYPE) || !$is($tokens[$i + 3], [',', ')'])) {
                $this->skipped[] = ['file' => $fileReference, 'line' => $name->getLine()];
                continue;
            }
            $plural = null;
            if ($name->getValue() === 't_plural') {
                // Both forms are string literals: `t_plural('%d star', '%d stars', count)`
                if (!$is($tokens[$i + 3], ',') || !isset($tokens[$i + 5]) || !$tokens[$i + 4]->test(\Twig\Token::STRING_TYPE) || !$is($tokens[$i + 5], [',', ')'])) {
                    $this->skipped[] = ['file' => $fileReference, 'line' => $name->getLine()];
                    continue;
                }
                $plural = (string) $tokens[$i + 4]->getValue();
            }
            $line = $tokens[$i + 2]->getLine();
            $this->addString((string) $tokens[$i + 2]->getValue(), $fileReference, $line, $plural, $this->twigNotesFor($notes, $name->getLine()));
        }
    }

    /**
     * The second argument of a `plural('one', 'other', ...)` call when it too is a string literal (`$first` is the index of the first one), else null.
     *
     * @param array $tokens The file's tokens
     * @param int $first The index of the first argument's token
     * @param int $count The number of tokens in the file
     * @return string|null The decoded second argument; null when it is not a string literal that ends the argument
     */
    private function pluralArgument(array $tokens, int $first, int $count): ?string
    {
        $comma = $this->skipWhitespace($tokens, $first + 1, $count);
        $second = $comma === null || $tokens[$comma] !== ',' ? null : $this->skipWhitespace($tokens, $comma + 1, $count);
        if ($second === null || !is_array($tokens[$second]) || $tokens[$second][0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $after = $this->skipWhitespace($tokens, $second + 1, $count);
        if ($after === null || !in_array($tokens[$after], [',', ')'], true)) {
            return null;
        }

        return $this->decodePhpString($tokens[$second][1]);
    }

    /**
     * The `translators:` comments of a PHP file: `// translators: ...` (and the `//` lines that follow it) and `/* translators: ... *\/`,
     * each with the line it ends on, its position among the tokens and its text, a line to each entry.
     *
     * @param array $tokens The file's tokens
     * @return list<array{end: int, index: int, lines: list<string>, block: bool}> The notes, in file order; `block` is true for a `/* ... *\/` note
     */
    private function phpNotes(array $tokens): array
    {
        $notes = [];
        $open = null;
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] === T_WHITESPACE) {
                continue;
            }
            if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                $open = null;
                continue;
            }
            $text = $token[1];
            if (str_starts_with($text, '//') || str_starts_with($text, '#')) {
                $line = trim(ltrim($text, '/#'));
                if ($open !== null && $notes[$open]['end'] + 1 === $token[2] && !$notes[$open]['block'] && $line !== '') {
                    $notes[$open]['lines'][] = $line;
                    $notes[$open]['end'] = $token[2];
                    continue;
                }
                $open = null;
                if (preg_match('/^translators:\s*(.*)$/i', $line, $match) === 1) {
                    $notes[] = ['end' => $token[2], 'index' => $index, 'lines' => $match[1] === '' ? [] : [$match[1]], 'block' => false];
                    $open = array_key_last($notes);
                }
                continue;
            }
            $open = null;
            $inner = trim(substr($text, 2, -2), "*\t\r\n ");
            if (preg_match('/^translators:/i', $inner) === 1) {
                $notes[] = ['end' => $token[2] + substr_count($text, "\n"), 'index' => $index, 'lines' => $this->noteLines(substr($inner, strlen('translators:'))), 'block' => true];
            }
        }

        return $notes;
    }

    /**
     * The non-empty lines of a note's text, without the comment markers.
     *
     * @param string $text The text of the note after `translators:`
     * @return list<string> The trimmed lines that are not empty
     */
    private function noteLines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim(ltrim(trim($line), '*'));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The note above the call on `$line` (the note ends on the line above it, or a block note before it on the same line). A note covers the first call that asks for it.
     *
     * @param list<array{end: int, index: int, lines: list<string>, block: bool}> $notes The file's translators' notes (see phpNotes())
     * @param int $line The line the call is on
     * @param int $index The position of the call's token among the file's tokens; only a note before it can cover it
     * @return list<string> The lines of the note that covers the call; empty when none does
     */
    private function notesFor(array $notes, int $line, int $index): array
    {
        foreach ($notes as $position => $note) {
            if (!isset($this->usedNotes[$position]) && $note['index'] < $index && ($note['end'] === $line - 1 || ($note['block'] && $note['end'] === $line))) {
                $this->usedNotes[$position] = true;

                return $note['lines'];
            }
        }

        return [];
    }

    /**
     * The `{# translators: ... #}` comments of a Twig template (the lexer drops comments), each with the line it ends on.
     *
     * @param string $source The template's source
     * @return list<array{end: int, lines: list<string>}> The notes, in order, with the line each one ends on and its lines of text
     */
    private function twigNotes(string $source): array
    {
        $notes = [];
        if (preg_match_all('/\{#-?\s*translators:(.*?)-?#\}/is', $source, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $index => $whole) {
                $notes[] = ['end' => substr_count($source, "\n", 0, $whole[1] + strlen($whole[0])) + 1, 'lines' => $this->noteLines($matches[1][$index][0])];
            }
        }

        return $notes;
    }

    /**
     * The note that covers the call on `$line`, if any. A note covers the first call that asks for it.
     *
     * @param list<array{end: int, lines: list<string>}> $notes The template's translators' notes (see twigNotes())
     * @param int $line The line the call is on
     * @return list<string> The lines of the note that covers the call on `$line`; empty when none does
     */
    private function twigNotesFor(array $notes, int $line): array
    {
        foreach ($notes as $position => $note) {
            if (!isset($this->usedNotes[$position]) && ($note['end'] === $line || $note['end'] === $line - 1)) {
                $this->usedNotes[$position] = true;

                return $note['lines'];
            }
        }

        return [];
    }

    /**
     * Scan a directory recursively for PHP and Twig files and extract strings.
     *
     * @param string $directory Directory to scan
     * @param string $basePath Base path for relative references
     */
    public function extractFromDirectory(string $directory, string $basePath = ''): void
    {
        if (empty($basePath)) {
            $basePath = $directory;
        }

        $directory = rtrim($directory, '/');

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'twig'], true)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        foreach ($files as $filePath) {
            $this->extractFromFile($filePath, $basePath);
        }
    }

    /**
     * Extract from specific file paths (PHP or Twig, told apart by the extension).
     *
     * @param string[] $files Array of file paths
     * @param string $basePath Base path for relative references
     */
    public function extractFromFiles(array $files, string $basePath = ''): void
    {
        sort($files);
        foreach ($files as $filePath) {
            $this->extractFromFile($filePath, $basePath);
        }
    }

    /**
     * Get all extracted strings.
     *
     * @return array<string, array<array{file: string, line: int}>> Each extracted string with the places it was found, keyed by the string
     */
    public function getStrings(): array
    {
        return $this->strings;
    }

    /**
     * The calls that could not be extracted because their first argument is not one string literal.
     *
     * @return list<array{file: string, line: int}> The file and line of each such call; empty when none was skipped
     */
    public function getSkipped(): array
    {
        return $this->skipped;
    }

    /**
     * Forget everything extracted so far (strings, details and skipped calls), to start a new template.
     */
    public function reset(): void
    {
        $this->skipped = [];
        $this->strings = [];
        $this->details = [];
    }

    /**
     * Generate a .pot file content string.
     *
     * A counted string (a plural call) is an entry with `msgid_plural` and one empty `msgstr[n]` for each of two forms; a string with a
     * placeholder is flagged `php-format`; the translator's notes above a call are the entry's `#.` lines. The template's creation
     * date stays the one of `$existing` (the template as it was) when the strings are the same, so an unchanged template is not rewritten.
     *
     * @param string $domain Translation domain name
     * @param string|null $existing The template file's current content, if there is one
     * @return string Valid gettext .pot file content
     */
    public function generatePot(string $domain = '', ?string $existing = null): string
    {
        $entries = [];
        foreach ($this->sortedKeys() as $key) {
            $detail = $this->details[$key];
            $references = array_map(static fn (array $ref): string => $ref['file'] . ':' . $ref['line'], $this->strings[$key]);
            $flags = PrintfFormat::hasPlaceholder($detail['id'] . ($detail['plural'] ?? '')) ? ['php-format'] : [];
            $entries[] = new PoEntry($detail['id'], $detail['plural'], $detail['plural'] === null ? [''] : ['', ''], null, $flags, $references, $detail['notes']);
        }

        $date = date('Y-m-d H:iO');
        if ($existing !== null) {
            $before = PoFile::parse($existing);
            $keys = static fn (array $list): array => array_map(static fn (PoEntry $e): string => $e->msgid . "\0" . ($e->msgidPlural ?? ''), $list);
            $kept = $before->headers['POT-Creation-Date'] ?? '';
            if ($kept !== '' && $keys($before->entries) === $keys($entries)) {
                $date = $kept;
            }
        }

        $headers = [
            'Project-Id-Version' => $domain,
            'Report-Msgid-Bugs-To' => '',
            'POT-Creation-Date' => $date,
            'PO-Revision-Date' => 'YEAR-MO-DA HO:MI+ZONE',
            'Last-Translator' => '',
            'Language-Team' => '',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ];

        return (new PoFile($headers, $entries, ["Translation template for {$domain}.", '']))->render();
    }

    /**
     * The keys of the extracted strings, in the order of their first reference (the file, then the line).
     *
     * @return list<string> The extracted strings, ordered by file path and then line
     */
    private function sortedKeys(): array
    {
        $sorted = $this->strings;
        uksort($sorted, function ($a, $b) use ($sorted) {
            $refA = $sorted[$a][0];
            $refB = $sorted[$b][0];
            $cmp = strcmp($refA['file'], $refB['file']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $refA['line'] <=> $refB['line'];
        });

        return array_map('strval', array_keys($sorted));
    }

    /**
     * Generate a .pot file without the header (legacy-compatible format).
     *
     * This produces output compatible with the old buildpot.php script,
     * which did not include a POT header.
     *
     * @return string POT entries without header
     */
    public function generatePotWithoutHeader(): string
    {
        $output = '';

        // Sort strings by their first reference for deterministic output
        $sorted = $this->strings;
        uksort($sorted, function ($a, $b) use ($sorted) {
            $refA = $sorted[$a][0];
            $refB = $sorted[$b][0];
            $cmp = strcmp($refA['file'], $refB['file']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $refA['line'] <=> $refB['line'];
        });

        foreach ($sorted as $msgid => $references) {
            // Use only the first reference (like the old buildpot.php)
            $ref = $references[0];
            $escaped = $this->escapeForPot($msgid);

            $output .= "#: {$ref['file']}:{$ref['line']}\n";
            $output .= "msgid \"{$escaped}\"\n";
            $output .= "msgstr \"\"\n";
            $output .= "\n";
        }

        return $output;
    }

    /**
     * Add a translatable string with its file reference.
     *
     * @param string $string The translatable string
     * @param string $file File path reference
     * @param int $line Line number
     * @param string|null $plural The plural source of a counted string
     * @param list<string> $notes The translator's notes written above the call
     */
    private function addString(string $string, string $file, int $line, ?string $plural = null, array $notes = []): void
    {
        $key = $plural === null ? $string : $string . "\0" . $plural;
        if (!isset($this->strings[$key])) {
            $this->strings[$key] = [];
            $this->details[$key] = ['id' => $string, 'plural' => $plural, 'notes' => []];
        }

        $this->strings[$key][] = [
            'file' => $file,
            'line' => $line,
        ];
        foreach ($notes as $note) {
            if (!in_array($note, $this->details[$key]['notes'], true)) {
                $this->details[$key]['notes'][] = $note;
            }
        }
    }

    /**
     * Whether the variable token at $index is declared as a property: a visibility, `static`, `var` or `readonly` before it (a type may come
     * between), so a local variable of a method, an assignment to `$this->title` and a `self::$title` are not.
     *
     * @param array $tokens The file's tokens
     * @param int $index The index of the variable token
     * @return bool True when the variable is declared as a property
     */
    private function isPropertyDeclaration(array $tokens, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if ($token === '?' || $token === '|') {
                continue;
            }
            if (!is_array($token)) {
                return false;
            }
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE], true)) {
                continue;
            }

            return in_array($token[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_VAR, T_READONLY], true);
        }

        return false;
    }

    /**
     * Skip whitespace/comment tokens and return the index of the next meaningful token.
     *
     * @param array $tokens Token array
     * @param int $start Start index
     * @param int $count Total token count
     * @return int|null Index of next meaningful token, or null if none found
     */
    private function skipWhitespace(array $tokens, int $start, int $count): ?int
    {
        for ($i = $start; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                if ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
            }
            return $i;
        }
        return null;
    }

    /**
     * Decode a PHP string token value (strip quotes, process escape sequences).
     *
     * @param string $raw Raw token value including quotes
     * @return string|null Decoded string value, or null if invalid
     */
    private function decodePhpString(string $raw): ?string
    {
        if (strlen($raw) < 2) {
            return null;
        }

        $quote = $raw[0];

        if ($quote === "'") {
            // Single-quoted string: only \\ and \' are escape sequences
            $inner = substr($raw, 1, -1);
            $result = str_replace("\\'", "'", $inner);
            $result = str_replace("\\\\", "\\", $result);
            return $result;
        }

        if ($quote === '"') {
            // Double-quoted string: full PHP escape sequence processing
            $inner = substr($raw, 1, -1);
            return stripcslashes($inner);
        }

        return null;
    }

    /**
     * Escape a string for inclusion in a .pot file msgid.
     *
     * @param string $string The string to escape
     * @return string Escaped string suitable for .pot file
     */
    private function escapeForPot(string $string): string
    {
        $string = str_replace('\\', '\\\\', $string);
        $string = str_replace('"', '\\"', $string);
        $string = str_replace("\n", '\\n', $string);
        $string = str_replace("\r", '\\r', $string);
        $string = str_replace("\t", '\\t', $string);
        return $string;
    }
}
