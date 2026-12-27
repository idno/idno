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
     * @param string                $text         The English text, with `sprintf` placeholders
     * @param list<string|int|self> $values       What fills the placeholders, in order; a Message is translated in its turn
     * @param bool                  $translatable False for a text shown as it is in every language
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
     * Several messages one after another as a list (`a, b, c`): each is joined to the ones before it by the translatable `%1$s, %2$s`, which the
     * reader's language may write with its own separator (the ideographic comma, for one).
     */
    public static function joined(self ...$parts): self
    {
        $joined = array_shift($parts) ?? self::verbatim('');
        foreach ($parts as $part) {
            // translators: %1$s is the start of a list of things already joined, or the first of them; %2$s is the next one: "(a), b"
            $joined = Message::of('%1$s, %2$s', $joined, $part);
        }

        return $joined;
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
     * @param \Closure(string): string $change Called with each text value, and returns what replaces it
     */
    public function withValues(\Closure $change): self
    {
        return new self($this->text, array_map(static fn (string|int|self $value): string|int|self => $value instanceof self ? $value->withValues($change) : (is_string($value) ? $change($value) : $value), $this->values), $this->translatable);
    }
}
