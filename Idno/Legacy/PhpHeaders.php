<?php

declare(strict_types=1);

namespace Idno\Legacy;

/**
 * Reads and changes the headers PHP itself holds for the response (`headers_list()`, `header_remove()`, `header()`), where the server API keeps a list:
 * not under the command line, and not once the output has begun. Where there is no list the header methods do nothing.
 */
final class PhpHeaders implements HeaderQueue
{
    /**
     * Whether PHP holds a header list that can be read and changed: not under the command line and not once output has begun.
     */
    public function listed(): bool
    {
        return !in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && !headers_sent();
    }

    /**
     * The header lines PHP holds for the response, or an empty list where there is no list.
     */
    public function queued(): array
    {
        return $this->listed() ? array_values(headers_list()) : [];
    }

    /**
     * Removes the header with this name from PHP's list, where there is one.
     */
    public function remove(string $name): void
    {
        if ($this->listed()) {
            header_remove($name);
        }
    }

    /**
     * Adds a header line to PHP's list, where there is one; `$replace` says whether it replaces an earlier header of the same name.
     */
    public function send(string $line, bool $replace): void
    {
        if ($this->listed()) {
            header($line, $replace);
        }
    }

    /**
     * The response status code PHP holds, or false when it holds none.
     */
    public function status(): int|false
    {
        return http_response_code();
    }

    /**
     * Sets the response status code, unless the output has begun.
     */
    public function setStatus(int $code): void
    {
        if (!headers_sent()) {
            http_response_code($code);
        }
    }

    /**
     * Takes back a status set earlier: back to 200 on a web server, and to none under the command line. Does nothing once the output has begun.
     */
    public function unsetStatus(): void
    {
        if (headers_sent()) {
            return;
        }
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            header('HTTP/1.1 0');
        } else {
            http_response_code(200);
        }
    }

    /**
     * The `Content-Type` PHP sends when none is set: its default mimetype, with the default charset added to a `text/` type; null when no mimetype is set.
     */
    public function defaultContentType(): ?string
    {
        $type = (string) ini_get('default_mimetype');
        if ($type === '') {
            return null;
        }
        $charset = (string) ini_get('default_charset');

        return $charset !== '' && str_starts_with($type, 'text/') ? $type . '; charset=' . $charset : $type;
    }

    /**
     * PHP's `default_mimetype` setting.
     */
    public function defaultMimetype(): string
    {
        return (string) ini_get('default_mimetype');
    }

    /**
     * Changes PHP's `default_mimetype` setting.
     */
    public function setDefaultMimetype(string $mimetype): void
    {
        ini_set('default_mimetype', $mimetype);
    }
}
