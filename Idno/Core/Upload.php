<?php

/**
 * What to tell a person whose upload PHP threw away.
 *
 * A request larger than post_max_size is dropped whole by PHP: its fields, its files and the form token in them. It reaches the
 * site with an empty $_POST and $_FILES, which looks like a form with no token. Page::post() and the controllers' page lifecycle
 * ask here first, so the person is told what happened and how large a request may be, instead of "Invalid token.".
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    class Upload
    {

        /**
         * A size written the way php.ini writes one ("2M", "512K", "1G", "8388608") as a number of bytes. Zero, a negative number
         * and an empty value mean "no limit" and give 0.
         *
         * @param string|int|false|null $setting
         */
        public static function bytes($setting): int
        {
            $setting = trim((string) $setting);
            if ($setting === '') {
                return 0;
            }
            $number = (float) $setting;
            switch (strtolower(substr($setting, -1))) {
                case 'g':
                    $number *= 1024;
                    // no break
                case 'm':
                    $number *= 1024;
                    // no break
                case 'k':
                    $number *= 1024;
            }

            return $number > 0 ? (int) $number : 0;
        }

        /**
         * The largest request body the server reads, in bytes (post_max_size); 0 for no limit.
         */
        public static function maxRequestSize(): int
        {
            return static::bytes(ini_get('post_max_size'));
        }

        /**
         * A number of bytes in the units people use: "2 MB", "1.5 MB", "512 KB".
         */
        public static function formatSize(int $bytes): string
        {
            $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
            $size  = (float) max(0, $bytes);
            $unit  = 0;
            while ($size >= 1024 && $unit < count($units) - 1) {
                $size /= 1024;
                $unit++;
            }
            $text = $unit === 0 ? (string) (int) $size : rtrim(rtrim(number_format($size, 1, '.', ''), '0'), '.');

            return $text . ' ' . $units[$unit];
        }

        /**
         * Did PHP throw this request's body away because it was larger than post_max_size? That is a POST of a form (multipart or
         * urlencoded: any other body is never parsed into fields) that holds no field and no file, whose declared Content-Length
         * is over the limit. A request with no Content-Length (chunked) is not recognised.
         *
         * @param string $method        The request's real method
         * @param bool   $hasFieldsOrFiles Whether $_POST or $_FILES holds anything
         * @param string $contentType   The request's Content-Type
         * @param mixed  $length        The declared Content-Length
         * @param int|null $limit       post_max_size in bytes; null reads it (0 is no limit)
         */
        public static function wasDropped(string $method, bool $hasFieldsOrFiles, string $contentType, $length, ?int $limit = null): bool
        {
            if (strtoupper($method) !== 'POST' || $hasFieldsOrFiles) {
                return false;
            }
            $type = strtolower(trim($contentType));
            if (!str_starts_with($type, 'multipart/form-data') && !str_starts_with($type, 'application/x-www-form-urlencoded')) {
                return false;
            }
            $limit ??= static::maxRequestSize();

            return $limit > 0 && is_numeric($length) && (int) $length > $limit;
        }

        /**
         * wasDropped() for the request being served, read from the superglobals (legacy pages).
         */
        public static function requestWasTooLarge(): bool
        {
            return static::wasDropped(
                (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
                !empty($_POST) || !empty($_FILES),
                (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
                $_SERVER['CONTENT_LENGTH'] ?? null
            );
        }

        /**
         * What a script (a signed API request) is answered, with the status 413, when its body was thrown away whole.
         */
        public static function requestTooLargeJson(): string
        {
            return (string) json_encode(['error' => 'request_too_large', 'message' => static::requestTooLargeMessage()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }

        /**
         * What to tell a person whose request was thrown away whole.
         */
        public static function requestTooLargeMessage(): string
        {
            return Idno::site()->language()->esc_(
                'What you sent was larger than this site accepts at once (%s), so none of it arrived and nothing was saved. Please try again with a smaller file, or with fewer files.',
                [static::formatSize(static::maxRequestSize())]
            );
        }

    }

}
