<?php

declare(strict_types=1);

namespace Idno\Http\Page;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A file field of a request, as `PageContext::file()` reads it. Only a file PHP itself received through HTTP is `received()`.
 */
final class Upload
{
    /**
     * @param UploadState $state what became of the field: whether a file was received, none was chosen, or it was refused or did not arrive whole
     * @param string $path the temporary file PHP made ('' unless received); the page moves or reads it, and PHP removes it when the request ends
     * @param string $name the client's name for the file reduced to a base name with control characters removed. It is a label only, never a
     *                     path: a page that stores a file under a name checks that name itself.
     * @param int $size the size of the file on disk (never the client's claim). A zero-byte file is received with size 0: the page decides what an empty file means.
     * @param string $type the media type the client declared, kept only when it is a well-formed `type/subtype` (lower case, no parameters,
     *                     at most 255 bytes), else ''. It is the client's word: it never decides how a file is served.
     * @param int $error PHP's `UPLOAD_ERR_*` code for a file that was not received (`UPLOAD_ERR_OK` when it was), for the message a page shows
     */
    public function __construct(
        public readonly UploadState $state,
        public readonly string $path = '',
        public readonly string $name = '',
        public readonly int $size = 0,
        public readonly string $type = '',
        public readonly int $error = UPLOAD_ERR_OK,
    )
    {
    }

    /**
     * An upload that stands for no file at all: nothing was chosen.
     *
     * @return self An upload in the missing state
     */
    public static function missing(): self
    {
        return new self(UploadState::Missing);
    }

    /**
     * Whether the file arrived whole and can be read at `$path`.
     *
     * @return bool True when the file was received
     */
    public function received(): bool
    {
        return $this->state === UploadState::Received;
    }

    /**
     * A file the site itself wrote (one it fetched from an address, say), received exactly when the file is there. Never built from a request.
     *
     * @param  string $path The path of the file
     * @param  string $name The name to give the file, cleaned as a client's name is
     * @param  string $type The media type of the file, cleaned as a client's is; empty when unknown
     * @return self The received upload, or a failed one when the file is not there or cannot be read
     */
    public static function serverFile(string $path, string $name, string $type = ''): self
    {
        $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
        if ($size === false) {
            return new self(UploadState::Failed, error: UPLOAD_ERR_NO_FILE);
        }

        return new self(UploadState::Received, $path, self::cleanName($name), $size, self::cleanType($type));
    }

    /**
     * One file of a request as PHP and Symfony describe it. Only a file PHP itself received through HTTP is received: a path a request
     * names in a field is never an upload.
     *
     * @param  UploadedFile $file The file as Symfony read it from the request
     * @return self The upload: received, too large, or failed, as PHP's error code and the file say
     */
    public static function fromUploadedFile(UploadedFile $file): self
    {
        $error = $file->getError();
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return new self(UploadState::TooLarge, error: $error);
        }
        if ($error !== UPLOAD_ERR_OK || !$file->isValid()) {
            return new self(UploadState::Failed, error: $error !== UPLOAD_ERR_OK ? $error : UPLOAD_ERR_NO_FILE);
        }

        $path = $file->getPathname();
        $size = is_file($path) && is_readable($path) ? @filesize($path) : false;
        if ($size === false) {
            return new self(UploadState::Failed, error: UPLOAD_ERR_NO_FILE);
        }

        return new self(UploadState::Received, $path, self::cleanName($file->getClientOriginalName()), $size, self::cleanType($file->getClientMimeType()));
    }

    /**
     * Every file of a field of a request's files: one file is a list of one, a list is each of its files (a slot with no file is left out).
     *
     * @param  mixed $field what `FileBag` holds under the name
     * @return list<self> One upload for each file of the field, none when the field holds none
     */
    public static function listFrom(mixed $field): array
    {
        $files = $field instanceof UploadedFile ? [$field] : (is_array($field) ? array_values($field) : []);

        $uploads = [];
        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                $uploads[] = self::fromUploadedFile($file);
            }
        }

        return $uploads;
    }

    /**
     * What the client called its file, kept as a label: no control character (C0, C1, NUL), no line or paragraph separator, no
     * direction override or isolate, only the part after the last `/` or `\`, nothing when that is empty or only dots or spaces, at
     * most 255 bytes cut on a character boundary.
     *
     * @param  string $name The file name the client gave
     * @return string The cleaned name, empty when nothing is left
     */
    public static function cleanName(string $name): string
    {
        $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        $name = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '';
        $parts = preg_split('#[/\\\\]#', $name) ?: [''];
        $base = (string) end($parts);

        if (trim($base, '. ') === '') {
            return '';
        }

        return mb_strcut($base, 0, 255, 'UTF-8');
    }

    /**
     * The type a client declared, when it is a media type: `type/subtype` of token characters, lower-cased, parameters dropped, at most 255 bytes.
     *
     * @param  string $type The media type the client declared
     * @return string The cleaned media type, empty when it is not a well-formed one
     */
    public static function cleanType(string $type): string
    {
        $type = strtolower(trim(explode(';', $type, 2)[0]));

        return strlen($type) <= 255 && preg_match('#\A[a-z0-9!\#$&^_.+*%\'`|~-]+/[a-z0-9!\#$&^_.+*%\'`|~-]+\z#', $type) === 1 ? $type : '';
    }
}
