<?php

declare(strict_types=1);

namespace Idno\Markdown;

/**
 * Whether a request for a post's permalink asks for its Markdown form: pure rules, on values the caller read.
 *
 * Three ways in: the suffix `.md` on the permalink's path, the query `?format=markdown` (or `?_t=markdown`, `?_t=md`), and an
 * `Accept` header that names `text/markdown` as the client's first choice. (`?_t=markdown` also asks any other page for its
 * Markdown form: that is the template type's doing, not this class's.)
 */
final class MarkdownRequest
{
    /** The ending that asks for Markdown: `/2026/hello.md` is the Markdown of `/2026/hello` */
    public const SUFFIX = '.md';
    public const MEDIA_TYPE = 'text/markdown';

    /**
     * The path without its `.md` suffix, or null when the path does not end in a path segment that has more than the suffix.
     *
     * `/2026/hello.md` gives `/2026/hello`. `/2026/.md` and `/2026/hello` give null.
     */
    public static function pathWithoutSuffix(string $path): ?string
    {
        if (!str_ends_with($path, self::SUFFIX)) {
            return null;
        }
        $stripped = substr($path, 0, -strlen(self::SUFFIX));
        if ($stripped === '' || str_ends_with($stripped, '/')) {
            return null;
        }

        return $stripped;
    }

    /**
     * Whether the request asks for Markdown. A `_t` of `markdown` or `md` always does. Any other `_t` says no. After that the
     * suffix says yes, then `format`, and the `Accept` header is asked only when the request names neither a type nor a format.
     *
     * @param bool  $suffix whether the request's path carried the `.md` suffix
     * @param mixed $format the request's `format` value
     * @param mixed $type   the request's `_t` value
     * @param mixed $accept the request's `Accept` header
     */
    public static function wanted(bool $suffix, mixed $format, mixed $type, mixed $accept): bool
    {
        if (is_string($type) && in_array(strtolower($type), ['markdown', 'md'], true)) {
            return true;
        }
        // A request that names another template type has chosen, over the suffix too: `/permalink.md?_t=json` is JSON
        if ((is_string($type) && $type !== '') || is_array($type)) {
            return false;
        }
        if ($suffix) {
            return true;
        }
        if (is_string($format) && strtolower($format) === 'markdown') {
            return true;
        }
        // A request that names another format has chosen: the Accept header is not asked
        if ((is_string($format) && $format !== '') || is_array($format)) {
            return false;
        }

        return is_string($accept) && self::acceptPrefersMarkdown($accept);
    }

    /**
     * Whether an `Accept` header names `text/markdown`, with a quality above 0 that no other range of the header exceeds.
     *
     * So `text/markdown, text/html` is Markdown (a tie goes to the type the client took the trouble to name),
     * `text/html, text/markdown;q=0.9` is HTML, and a header that does not name the type (a browser's, or a bare `*` range)
     * is never Markdown.
     */
    public static function acceptPrefersMarkdown(string $accept): bool
    {
        if (strlen($accept) > 2000) {
            return false;
        }
        $markdown = null;
        $others = 0.0;
        foreach (explode(',', $accept) as $range) {
            $parameters = explode(';', $range);
            $type = strtolower(trim((string) array_shift($parameters)));
            if ($type === '') {
                continue;
            }
            $quality = 1.0;
            foreach ($parameters as $parameter) {
                if (preg_match('/^\s*q\s*=\s*([0-9]*\.?[0-9]*)\s*$/i', $parameter, $match) === 1) {
                    $quality = max(0.0, min(1.0, (float) $match[1]));
                }
            }
            if ($type === self::MEDIA_TYPE) {
                $markdown = max($markdown ?? 0.0, $quality);
            } else {
                $others = max($others, $quality);
            }
        }

        return $markdown !== null && $markdown > 0.0 && $markdown >= $others;
    }
}
