<?php

declare(strict_types=1);

namespace Tests\Templating;

use PHPUnit\Framework\TestCase;
use Tests\Fixtures\BundledTemplates;
use Twig\Environment;
use Twig\Lexer;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Token;

/**
 * Every word a reader sees in the built-in look and in mail goes through `t()`, `t_html()` or `t_plural()`, so that a site set to
 * another language does not show a label, a button or a sentence in English. The guard reads each Twig template of the types
 * `default`, `email` and `email-text` of core and the bundled plugins with Twig's own lexer
 * and reports each run of two or more letters that Twig did not print through a function: the text between tags, and the
 * values of `title`, `alt`, `placeholder` and `aria-label` (and the `value` of a submit, button or reset input); in a plain-text mail, all the text.
 * The `.tpl.php` templates (the `classic` ones, which feeds and ActivityPub draw, and a third party's) are not read, and neither is a word
 * a Twig expression prints (`{{ x ? 'Yes' : 'No' }}`). What is allowed is listed in
 * `fixtures/untranslated-text-allowlist.php`.
 */
final class UntranslatedTemplateTextTest extends TestCase
{
    private const MARK = "\x01";

    /**
     * Catches: a label, a button or an `alt` written in English in a template, shown in English on a site set to another language.
     */
    public function testEveryWordTheBuiltInLookShowsIsTranslatable(): void
    {
        $root = dirname(__DIR__, 2);
        /** @var array<string, array<string, string>> $allowed */
        $allowed = require __DIR__ . '/fixtures/untranslated-text-allowlist.php';

        $found = [];
        foreach (self::templates($root) as $relative => $path) {
            $source = (string) file_get_contents($path);
            foreach (self::wordsIn($source, str_ends_with($path, '.txt.twig'), $relative) as $word) {
                $found[$relative][$word] = true;
            }
        }

        $untranslated = [];
        foreach ($found as $file => $words) {
            foreach (array_keys($words) as $word) {
                if (!isset($allowed[$file][$word])) {
                    $untranslated[] = $file . ': ' . $word;
                }
            }
        }
        $this->assertSame([], $untranslated, 'text of a template that is outside t(), t_html() and t_plural() (or an entry for untranslated-text-allowlist.php)');

        $stale = [];
        foreach ($allowed as $file => $words) {
            foreach ($words as $word => $reason) {
                $this->assertNotSame('', trim($reason), $file . ': an allowed word needs its reason');
                if (!isset($found[$file][$word])) {
                    $stale[] = $file . ': ' . $word;
                }
            }
        }
        $this->assertSame([], $stale, 'an entry of untranslated-text-allowlist.php that matches nothing');
    }

    /**
     * Catches: the guard going blind to one place text hides (an attribute, the text between tags, a plain-text mail), so a new
     * untranslated label there passes.
     */
    public function testTheScannerFindsTheTextAReaderSees(): void
    {
        $this->assertSame(['Save'], self::wordsIn('<button>Save</button>', false), 'between tags');
        $this->assertSame(['Bold', 'Insert', 'photo', 'Search', 'Close'], self::wordsIn('<a title="Bold" href="/x">{{ t(\'Done\') }}</a><img alt="Insert photo"><input placeholder=\'Search\'><i aria-label="Close"></i>', false), 'the four attributes');
        $this->assertSame(['Hello', 'welcome'], self::wordsIn('Hello {{ name }}, welcome', true), 'a plain-text mail');
        $this->assertSame(['Hello'], self::wordsIn('<p>{% if x %}Hello {% endif %}{{ t(\'Welcome\') }}</p>', false), 'text around a statement');
        $this->assertSame([], self::wordsIn('<a class="btn" href="https://example.org/a" title="{{ t(\'Bold\') }}">{{ t_html(\'<b>Go</b>\') }}</a> &times; &nbsp; <!-- Comment --> {# Note #} <script>var word = "x";</script><style>.a { color: red }</style> https://example.org/path <b>A</b> 12 <code>bin/console</code><pre>php run</pre> you@example.org <!DOCTYPE html>', false), 'translated, entities, comments, scripts, styles, code, web and mail addresses, the document type, single letters, numbers');
        $this->assertSame(['Are', 'you', 'sure'], self::wordsIn('{{ action_link(u, t(\'Go\'), {}, {class: \'btn\', \'confirm-text\': "Are you sure?"}) }}{{ action_link(u, t(\'Go\'), {}, {\'confirm-text\': t(\'Are you sure?\'), title: x ? \'Yes\' : \'No\'}) }}', false), 'the text a hash hands to a link');
        $this->assertSame(['Éteindre'], self::wordsIn('<p>Éteindre</p>', false), 'letters beyond ASCII');
        $this->assertSame(['Save', 'now'], self::wordsIn('<button{% if x %} disabled{% endif %} title="Save now">{{ t(\'Go\') }}</button>', false), 'an attribute after a Twig tag that follows the tag name');
        $this->assertSame(['Send', 'Reset'], self::wordsIn('<input type="submit" value="Send"><input value=\'Reset\' type=reset><input type="text" value="Typed"><input type="hidden" value="secret">', false), 'the value of a button input');
    }

    /**
     * Catches: a list or a sentence put together in a template with an English word between its parts (`{{ last ? \' and \' : \', \' }}`, `a ~ \' on \' ~ b`, a comma `a ~ \', \' ~ b`),
     * which no translator can reorder or replace: the joiner has to be a string of its own (`t(\'%1$s and %2$s\')`).
     */
    public function testNoTemplateJoinsWordsWithAnEnglishJoiner(): void
    {
        $this->assertSame([', ', ' and ', 'on ', '、 '], self::joinersIn('{{ x ? \', \' : \' and \' }}{% set y = a ~ \'on \' ~ b %}{{ t(\'and\') }}{{ \'android\' }}{{ \'and\' }}{{ list|join(\', \') }}{{ a ~ \'、 \' ~ b }}{{ \',\' }}'), 'a joiner with a space at one side (words, or a comma), and not a word that merely starts with one, a lone word or a comma alone');

        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (self::templates($root) as $relative => $path) {
            foreach (self::joinersIn((string) file_get_contents($path), $relative) as $joiner) {
                $found[] = $relative . ': ' . json_encode($joiner);
            }
        }
        $this->assertSame([], $found, 'a Twig expression that puts an English joiner between two values: make the sentence one string');
    }

    /**
     * Finds the English joiners (`and`, `or`, a comma and the like) a template puts between two values.
     *
     * @return list<string> each string a Twig expression holds that is only an English joiner with white space at an edge, in order
     */
    private static function joinersIn(string $source, string $name = 'source'): array
    {
        static $lexer = null;
        $lexer ??= new Lexer(new Environment(new ArrayLoader()));
        $stream = $lexer->tokenize(new Source($source, $name));
        $joiners = [];
        $before = [null, null];
        while (!$stream->isEOF()) {
            $token = $stream->getCurrent();
            // `|join(', ')` writes a list of technical names (settings, file kinds): only a comma put BETWEEN two values with `~` is a sentence
            $inJoin = $before[0] !== null && $before[0]->test(Token::NAME_TYPE, 'join') && $before[1] !== null && ($before[1]->test(Token::PUNCTUATION_TYPE, '(') || $before[1]->test(Token::OPERATOR_TYPE, '('));
            $before = [$before[1], $token];
            if (!$inJoin && $token->test(Token::STRING_TYPE) && preg_match('~^\s*(?:and|or|on|by|of|to|in|at|for|with|from|[,、，])\s*$~iu', $token->getValue()) === 1 && $token->getValue() !== trim($token->getValue())) {
                $joiners[] = $token->getValue();
            }
            $stream->next();
        }

        return $joiners;
    }

    /**
     * Finds the words a template prints without passing them through a translation function.
     *
     * @return list<string> each run of two or more letters (once) the template prints outside a translation function, in order
     */
    public static function wordsIn(string $source, bool $plainText, string $name = 'source'): array
    {
        static $lexer = null;
        $lexer ??= new Lexer(new Environment(new ArrayLoader()));
        $stream = $lexer->tokenize(new Source($source, $name));
        // The template as the reader's browser would get it, with each Twig tag (anything Twig computes) as one mark
        $text = '';
        $literals = [];
        $keys = ['confirm-text', 'title', 'label', 'placeholder', 'alt', 'aria-label'];
        $before = [null, null];
        while (!$stream->isEOF()) {
            $token = $stream->getCurrent();
            // A word a hash passes to a function under a key that is shown to the reader (`{confirm-text: 'Are you sure?'}`)
            if ($token->test(Token::STRING_TYPE) && $before[1] !== null && $before[1]->test(Token::PUNCTUATION_TYPE, ':')
                && $before[0] !== null && ($before[0]->test(Token::NAME_TYPE) || $before[0]->test(Token::STRING_TYPE)) && in_array($before[0]->getValue(), $keys, true)) {
                $literals[] = $token->getValue();
            }
            $before = [$before[1], $token];
            if ($token->test(Token::TEXT_TYPE)) {
                $text .= $token->getValue();
            } elseif ($token->test(Token::VAR_START_TYPE) || $token->test(Token::BLOCK_START_TYPE)) {
                $text .= self::MARK;
            }
            $stream->next();
        }

        // A Twig tag between a tag's name and its attributes (`<button{% if x %} disabled{% endif %} title="...">`) is white space to the tag pattern
        $text = str_replace(self::MARK, ' ', $text);

        $shown = $literals;
        if ($plainText) {
            $shown[] = $text;
        } else {
            $text = preg_replace(['~<!--.*?-->~s', '~<!(?!--)[^>]*>~', '~<(script|style|code|pre|kbd|samp)\b[^>]*>.*?</\1\s*>~is'], ' ', $text) ?? $text;
            $tag = '~<[a-zA-Z][a-zA-Z0-9:-]*(?:\s+[^\s"\'<>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>]+))?)*\s*/?>~s';
            if (preg_match_all($tag, $text, $tags) > 0) {
                foreach ($tags[0] as $element) {
                    $names = 'title|alt|placeholder|aria-label';
                    // The label of a button made with an input
                    if (preg_match('~^<input\b(?=[^>]*\stype\s*=\s*["\']?(?:submit|button|reset)\b)~i', $element) === 1) {
                        $names .= '|value';
                    }
                    if (preg_match_all('~\s(?:' . $names . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>]+))~i', $element, $values, PREG_SET_ORDER) > 0) {
                        foreach ($values as $value) {
                            $shown[] = $value[1] . ($value[2] ?? '') . ($value[3] ?? '');
                        }
                    }
                }
            }
            $between = preg_split($tag, $text) ?: [];
            foreach ($between as $piece) {
                $shown[] = preg_replace('~</?[a-zA-Z][^>]*>~', ' ', $piece) ?? $piece;
            }
        }

        $words = [];
        foreach ($shown as $piece) {
            $piece = preg_replace(['~&(?:#[0-9]+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);~', '~(?:https?|mailto):[^\s"\'<>]*~i', '~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u'], ' ', $piece) ?? $piece;
            if (preg_match_all('~\p{L}{2,}~u', $piece, $runs) > 0) {
                foreach ($runs[0] as $run) {
                    $words[$run] = true;
                }
            }
        }

        return array_map('strval', array_keys($words));
    }

    /**
     * Finds the Twig templates of the project.
     *
     * @return array<string, string> the Twig templates of the three types, of core and the bundled plugins: project-relative path => path
     */
    private static function templates(string $root): array
    {
        $found = [];
        foreach (BundledTemplates::twigTemplates($root) as $logical => $path) {
            $found[substr($path, strlen($root) + 1)] = $path;
        }
        ksort($found);

        return $found;
    }
}
