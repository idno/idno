<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

/**
 * The plain text the plugin keeps of what people typed, and the limits it keeps it to. Pure.
 */
final class Text
{
    /** Longest context a reporter can add, in characters */
    public const DESCRIPTION_LENGTH = 1000;

    /** Longest note or ban reason an administrator can write, in characters */
    public const NOTE_LENGTH = 2000;

    /** How many reports one member can file in RATE_WINDOW seconds */
    public const RATE_LIMIT = 10;

    public const RATE_WINDOW = 3600;

    /** How many times one member can report the same thing while its case is open */
    public const REPEAT_LIMIT = 5;

    /** How much of a post's text a case keeps, in characters */
    public const SNAPSHOT_LENGTH = 5000;

    /**
     * Plain text of what a person typed: no tags, no control characters, no more than $length characters. It is still escaped wherever it is printed.
     */
    public static function clean(mixed $text, int $length): string
    {
        $text = is_string($text) ? $text : '';
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = strip_tags($text);
        $text = preg_replace('/[^\P{C}\n]+/u', '', $text) ?? '';
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';

        return trim(mb_substr(trim($text), 0, $length));
    }

    /**
     * The context a reporter gave, as plain text cut to `DESCRIPTION_LENGTH` characters.
     */
    public static function description(mixed $text): string
    {
        return self::clean($text, self::DESCRIPTION_LENGTH);
    }

    /** The text of a piece of HTML: line breaks where blocks end, no tags, entities decoded. */
    public static function plain(string $html, int $length = self::SNAPSHOT_LENGTH): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::clean($text, $length);
    }

    /** A value as a string when it is text or an id object; anything else is the empty string. */
    public static function id(mixed $id): string
    {
        return (is_scalar($id) || (is_object($id) && method_exists($id, '__toString'))) ? (string) $id : '';
    }

    /** Is this value shaped like the id of a record (and so fit to be looked up)? */
    public static function isId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9-]+$/', $id) === 1;
    }
}
