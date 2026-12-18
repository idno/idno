<?php

declare(strict_types=1);

namespace Idno\Security;

/**
 * What NativeSession::configure() sets before a session handler is installed: whether the session cookie is `Secure` (the site is served over https).
 */
final class SessionSettings
{
    /**
     * @param bool $secure whether the site is served over https, so that the session cookie is marked `Secure`
     */
    public function __construct(
        public readonly bool $secure,
    )
    {
    }
}
