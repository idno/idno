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

    /**
     * Static helpers for file uploads: what the server's PHP settings allow, how to word a limit
     * for a person, and how to tell that a request was thrown away for being too large.
     *
     * Forms use limitsForForm() or limitText() to say how large a file may be, and
     * messageFor() to explain a file that did not arrive. Sizes are always in bytes unless a
     * method says it returns text, and 0 means "no limit".
     */
    class Upload
    {

        /**
         * The kinds of image a browser can show, by media type, with the name a member knows them by.
         */
        const IMAGE_TYPES = [
            'image/jpeg'    => 'JPEG',
            'image/png'     => 'PNG',
            'image/gif'     => 'GIF',
            'image/webp'    => 'WebP',
            'image/avif'    => 'AVIF',
            'image/svg+xml' => 'SVG',
        ];

        /**
         * The file extension a stored picture of each kind is given.
         */
        const IMAGE_EXTENSIONS = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
        ];

        /**
         * A size written the way php.ini writes one ("2M", "512K", "1G", "8388608") as a number of bytes. Zero, a negative number
         * and an empty value mean "no limit" and give 0.
         *
         * @param  string|int|false|null $setting The value of a php.ini size setting, such as `ini_get('post_max_size')` returns
         * @return int Bytes.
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
         *
         * @return int The size in bytes; 0 when there is no limit
         */
        public static function maxRequestSize(): int
        {
            return static::bytes(ini_get('post_max_size'));
        }

        /**
         * The largest single file the server keeps, in bytes: upload_max_filesize, or post_max_size when that is smaller (a file
         * cannot be larger than the request that carries it). 0 for no limit.
         *
         * @return int The size in bytes; 0 when there is no limit
         */
        public static function maxFileSize(): int
        {
            return static::smallerLimit(static::bytes(ini_get('upload_max_filesize')), static::maxRequestSize());
        }

        /**
         * The smaller of two limits in bytes, where 0 is no limit.
         *
         * @param int $first  One limit in bytes; 0 for no limit
         * @param int $second The other limit in bytes; 0 for no limit
         * @return int The smaller limit that is set; 0 when neither is set
         */
        public static function smallerLimit(int $first, int $second): int
        {
            $limits = array_filter([$first, $second]);

            return $limits ? (int) min($limits) : 0;
        }

        /**
         * How many files one request can carry (max_file_uploads); 0 for no limit.
         *
         * @return int The number of files; 0 when there is no limit
         */
        public static function maxFiles(): int
        {
            return max(0, (int) ini_get('max_file_uploads'));
        }

        /**
         * The value for the accept attribute of a file input that takes pictures: the media types
         * of IMAGE_TYPES, comma separated.
         *
         * @return string The media types, such as `image/jpeg,image/png`
         */
        public static function imageAccept(): string
        {
            return implode(',', array_keys(static::IMAGE_TYPES));
        }

        /**
         * Is this file one of the kinds of image a browser can show? Decided from the content of the file (and, for SVG, which has
         * no signature, from its name).
         *
         * @param string $path Where the file is on disk. A missing file is not an image.
         * @param string $name The name the file was uploaded with, used only for SVG.
         * @return bool True when the file is an image a browser can show; false for a missing file or any other kind
         */
        public static function isShowableImage(string $path, string $name = ''): bool
        {
            if ($path === '' || !is_file($path)) {
                return false;
            }
            if (\Idno\Entities\File::isSVG($path, $name)) {
                return true;
            }
            $information = @getimagesize($path);

            return is_array($information) && isset($information['mime']) && isset(static::IMAGE_TYPES[$information['mime']]) && $information['mime'] !== 'image/svg+xml';
        }

        /**
         * A name for storing an uploaded picture under: 32 random hex characters and the extension of the kind of image the file is
         * ("jpg", "png", "gif", "webp", "avif", "svg"). Nothing of the name the file was uploaded with is kept: that name can say
         * who or what is in the picture, it ends up in the picture's public address, and two files often share one. The kind is
         * decided as isShowableImage() decides it, so a PNG sent as "photo.jpg" is named ".png". A file that is not one of those
         * kinds gets a name with no extension.
         *
         * @param string $path Where the file is on disk.
         * @param string $name The name the file was uploaded with, used only to tell an SVG.
         * @return string The random name with the extension of the image kind; without an extension for any other file
         */
        public static function randomImageName(string $path, string $name = ''): string
        {
            $random = bin2hex(random_bytes(16));
            if ($path === '' || !is_file($path)) {
                return $random;
            }
            if (\Idno\Entities\File::isSVG($path, $name)) {
                return $random . '.svg';
            }
            $information = @getimagesize($path);
            $extension   = is_array($information) ? (static::IMAGE_EXTENSIONS[$information['mime'] ?? ''] ?? '') : '';

            return $extension !== '' ? $random . '.' . $extension : $random;
        }

        /**
         * The limits as a sentence for a form, as plain text: "Up to 2 MB per file, 8 MB in all." Empty when the server sets no limit.
         *
         * @param bool $several True for a form that takes more than one file, which adds the total for the request.
         * @return string The sentence in the site's language; an empty string when there is no file size limit
         */
        public static function limitSentence(bool $several = false): string
        {
            $language = Idno::site()->language();
            $file     = static::maxFileSize();
            $total    = static::maxRequestSize();
            if (!$file) {
                return '';
            }
            if ($several && $total && $total > $file) {
                return $language->_('Up to %s per file, %s in all.', [static::formatSize($file), static::formatSize($total)]);
            }

            return $language->_('Up to %s.', [static::formatSize($file)]);
        }

        /**
         * limitSentence(), escaped for markup.
         *
         * @param bool $several See limitSentence().
         * @return string The sentence with HTML entities escaped
         */
        public static function limitText(bool $several = false): string
        {
            return htmlentities(static::limitSentence($several), ENT_QUOTES, 'UTF-8');
        }

        /**
         * What a form that takes files shows and checks, as plain values (the template escapes them): the two limits in bytes and in
         * words, the sentence, and the picture kinds.
         *
         * @param bool $several True for a form that takes more than one file, which adds the total for the request to the sentence.
         * @return array{max_file: int, max_total: int, file_size: string, total_size: string, text: string, image_kinds: list<string>, image_accept: string}
         *               The limits in bytes (0 for none) and in words (empty for none), the sentence, the picture kinds and the accept value.
         */
        public static function limitsForForm(bool $several = false): array
        {
            $file  = static::maxFileSize();
            $total = static::maxRequestSize();

            return [
                'max_file'     => $file,
                'max_total'    => $total,
                'file_size'    => $file ? static::formatSize($file) : '',
                'total_size'   => $total ? static::formatSize($total) : '',
                'text'         => static::limitSentence($several),
                'image_kinds'  => array_values(static::IMAGE_TYPES),
                'image_accept' => static::imageAccept(),
            ];
        }

        /**
         * What to tell a member about a file that was not received: the limit for one that was too large, "did not finish" for one cut
         * short, "could not store" for a fault of the site (logged), "no file arrived" for none. Empty for a file that was received.
         * The file's name is escaped.
         *
         * @param \Idno\Http\Page\UploadState $state What happened to the file.
         * @param string $name  The name the file was sent with ('' when unknown)
         * @param int    $error PHP's UPLOAD_ERR_ code, to tell a cut-short upload from a fault of the site
         * @return string Markup-safe text, in the site's language.
         */
        public static function messageFor(\Idno\Http\Page\UploadState $state, string $name, int $error = 0): string
        {
            $language = Idno::site()->language();
            $file     = $name !== '' ? '"' . $name . '"' : $language->_('The file');

            switch ($state) {
                case \Idno\Http\Page\UploadState::Received:
                    return '';
                case \Idno\Http\Page\UploadState::Missing:
                    return $language->esc_('No file arrived, so nothing was saved.');
                case \Idno\Http\Page\UploadState::TooLarge:
                    if ($limit = static::maxFileSize()) {
                        return $language->esc_('%s is too large: this site accepts files of up to %s. Nothing was saved.', [$file, static::formatSize($limit)]);
                    }

                    return $language->esc_('%s is larger than this site accepts. Nothing was saved.', [$file]);
                default:
                    if ($error === UPLOAD_ERR_PARTIAL) {
                        return $language->esc_('%s did not finish uploading. Nothing was saved: please try again.', [$file]);
                    }
                    // No temporary folder, a disk that can't be written, an extension: the site's problem
                    Idno::site()->logging()->error('An upload failed with PHP upload error ' . $error);

                    return $language->esc_('This site could not store %s. Nothing was saved. The problem is with the site, not with your file: please tell its administrator.', [$file]);
            }
        }

        /**
         * A number of bytes in the units people use: "2 MB", "1.5 MB", "512 KB". Units are not translated.
         *
         * @param int $bytes The number of bytes; a negative number counts as 0
         * @return string The size with its unit, such as `2 MB`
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
         * @return bool True when the body was thrown away for being larger than the limit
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
         * wasDropped() for the request being served, read from the superglobals. For legacy pages,
         * which have no Request object to ask.
         *
         * @return bool True when the request's body was thrown away for being larger than post_max_size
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
         * What a script (a signed API request) is answered, with the status 413, when its body was thrown away whole:
         * JSON with `error` (`request_too_large`) and a `message`.
         *
         * @return string The JSON text
         */
        public static function requestTooLargeJson(): string
        {
            return (string) json_encode(['error' => 'request_too_large', 'message' => static::requestTooLargeMessage()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }

        /**
         * What to tell a person whose request was thrown away whole: how large a request may be, and to try again
         * with less. Markup-safe.
         *
         * @return string The message in the site's language, with HTML entities escaped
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
