<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\UrlValidator;
use Idno\Core\Webmention;
use Idno\Core\Webservice;
use Idno\Http\Webmention\WebmentionSources;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Adapts the webmention endpoint's work on a source to the legacy application: the address check, the fetch (through the client that refuses private
 * networks on every hop), the microformats parser and the site's own addresses. The fetch is a method of its own so that a test can call it on mock
 * clients (`Webservice::useClient()`).
 */
final class LegacyWebmentionSources implements WebmentionSources
{
    private const LEVELS = ['debug', 'info', 'warning', 'error'];

    /**
     * Takes the logger (fetched when something is logged) and the site's own addresses.
     *
     * @param \Closure(): LoggerInterface $logger the site's logger, fetched when something is logged: it needs the legacy application
     */
    public function __construct(
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
        private readonly LegacyIdentityAddresses $addresses,
    )
    {
    }

    /**
     * Whether the source address is one the site may fetch (an http or https address that is not on a private or reserved network).
     */
    public function isSafe(string $source): bool
    {
        return UrlValidator::isSafeUrl($source);
    }

    /**
     * Fetches the source through the remote client, which refuses private and reserved networks on every hop. False when it cannot be fetched.
     */
    public function fetch(string $source): array|false
    {
        return Webservice::safeSend('get', $source);
    }

    /**
     * The microformats2 data of the fetched page, read relative to the source address.
     */
    public function parse(string $content, string $source): array
    {
        return Webmention::parseContent($content, $source);
    }

    /**
     * Whether an address is on the site's own host, in any spelling, scheme or port.
     */
    public function isLocal(string $url): bool
    {
        // on the host of one of the site's addresses, in any spelling, scheme or port: the rule webmentions use for the site's own host (a source on this
        // host with another port is no other site's)
        return $this->addresses->current()->isOnSiteHost($url);
    }

    /**
     * Writes a line to the site's log at the level (`debug`, `info`, `warning` or `error`). Throws an `\InvalidArgumentException` for any other level.
     */
    public function log(string $level, string $message): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('No such log level: ' . $level);
        }
        ($this->logger)()->{$level}($message);
    }
}
