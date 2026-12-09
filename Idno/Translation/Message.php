<?php

declare(strict_types=1);

namespace Idno\Translation;

use Idno\Templating\TemplateTranslation;

/**
 * A sentence for a reader that is built where the reader's language is not known: its English text (with `sprintf` placeholders) and the
 * values that fill them. The class that builds it (a check, a form error, an exception) makes it from a literal, `Message::of('Choose a
 * username.')`, which `build-lang` extracts; whoever shows it chooses the language: `translated()` for a page, `english()` for a terminal
 * or a log. The text is plain text, never markup: whoever prints it escapes it.
 */
final class Message
{
    /**
     * @param list<string|int|self> $values
     */
    private function __construct(private readonly string $text, private readonly array $values, private readonly bool $translatable)
    {
    }

    /**
     * A sentence to translate. The first argument is a string literal (that is what `build-lang` reads); the values fill its placeholders. A
     * value that is itself a `Message` is translated in its turn.
     */
    public static function of(string $text, string|int|self ...$values): self
    {
        return new self($text, array_values($values), true);
    }

    /**
     * A text that is shown as it is, in every language: the words of a library or of the server, which no catalogue holds.
     */
    public static function verbatim(string $text): self
    {
        return new self('%s', [$text], false);
    }

    /**
     * Several messages one after another, with the same text between them (`a, b, c`): the separator is not translated.
     */
    public static function joined(string $separator, self ...$parts): self
    {
        return new self(implode(str_replace('%', '%%', $separator), array_fill(0, count($parts), '%s')), array_values($parts), false);
    }

    /**
     * The sentence in the language of a page. A translation that does not fit its values is the English text.
     */
    public function translated(TemplateTranslation $translation): string
    {
        $values = array_map(static fn (string|int|self $value): string|int => $value instanceof self ? $value->translated($translation) : $value, $this->values);

        return $this->translatable ? $translation->translate($this->text, $values) : vsprintf($this->text, $values);
    }

    /**
     * The sentence in English: for a terminal, a log or an exception's message.
     */
    public function english(): string
    {
        return vsprintf($this->text, array_map(static fn (string|int|self $value): string|int => $value instanceof self ? $value->english() : $value, $this->values));
    }

    /**
     * The same sentence with each text value changed by `$change` (to take the server's own path out of what a page shows).
     *
     * @param \Closure(string): string $change
     */
    public function withValues(\Closure $change): self
    {
        return new self($this->text, array_map(static fn (string|int|self $value): string|int|self => $value instanceof self ? $value->withValues($change) : (is_string($value) ? $change($value) : $value), $this->values), $this->translatable);
    }
}
