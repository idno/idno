<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere;

use Idno\Exceptions\TechnicalException;

/**
 * A PDS (or an authorization server) refused a request. The message holds the HTTP status and the name of the error only: never what the server
 * wrote in its answer, and never a token, so it can be logged and kept as it is.
 */
final class XrpcException extends TechnicalException
{
    private readonly string $errorName;

    /**
     * @param string $what   What was being done ("XRPC error", "Token refresh failed")
     * @param int    $status The HTTP status of the answer
     * @param mixed  $error  The "error" field of the answer, if it had one; kept only if it has the shape of a name
     */
    public function __construct(string $what, private readonly int $status, mixed $error = null)
    {
        $this->errorName = is_string($error) && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $error) === 1 ? $error : '';

        parent::__construct($what . ' (' . $status . ')' . ($this->errorName !== '' ? ': ' . $this->errorName : ''));
    }

    /**
     * The HTTP status of the refused answer.
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * @return string The name of the error ("InvalidSwap", "RecordNotFound", "invalid_grant"); may be empty
     */
    public function getErrorName(): string
    {
        return $this->errorName;
    }
}
