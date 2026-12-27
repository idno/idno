<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

/**
 * A request the Micropub endpoint refuses: the status, the Micropub error code (`invalid_request`, `unauthorized`, ...) and a description for the client; for `insufficient_scope`, also the scope the client should ask for.
 */
final class MicropubError extends \RuntimeException
{
    /**
     * @param int $status The HTTP status to answer with
     * @param string $error The Micropub error code
     * @param string $description What is wrong, for the client
     * @param string|null $scope For `insufficient_scope`, the scope the client should ask for
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $description,
        public readonly ?string $scope = null,
    )
    {
        parent::__construct($description);
    }

    /**
     * The refusal of a request that carries no valid access token (401).
     */
    public static function unauthorized(): self
    {
        return new self(401, 'unauthorized', 'A valid access token is required');
    }

    /**
     * The refusal of an access token that was not approved for what the request asks: `$scope` is the one the client should ask for.
     *
     * @param string $scope The scope the client should ask for
     */
    public static function insufficientScope(string $scope): self
    {
        return new self(403, 'insufficient_scope', 'This access token was not approved for the scope "' . $scope . '"', $scope);
    }
}
