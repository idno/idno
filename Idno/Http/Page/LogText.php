<?php

declare(strict_types=1);

namespace Idno\Http\Page;

/**
 * A value from a request or from another site, as it may appear in a log line: every control character (0x00-0x1F, 0x7F) replaced with "?"
 * and at most a given number of bytes kept.
 */
final class LogText
{
    public const DEFAULT_LENGTH = 200;

    /**
     * A value that people read (a reason on the plugins page): each run of control characters becomes one space. Not bounded.
     */
    public static function plain(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
    }

    /**
     * A value made safe for one log line: each control character becomes `?` and no more than `$length` bytes are kept. Use it for anything a visitor or another site supplied.
     */
    public static function clean(string $value, int $length = self::DEFAULT_LENGTH): string
    {
        return substr((string) preg_replace('/[\x00-\x1F\x7F]/', '?', $value), 0, max(0, $length));
    }
}
