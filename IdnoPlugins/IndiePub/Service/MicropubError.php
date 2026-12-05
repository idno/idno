<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

/**
 * A request the Micropub endpoint refuses: the status, the Micropub error code (`invalid_request`, `unauthorized`, ...) and a description for the client.
 */
final class MicropubError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $description,
    )
    {
        parent::__construct($description);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'unauthorized', 'A valid access token is required');
    }
}
