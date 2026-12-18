<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Http;

use Idno\Http\Controller\Permalink\Permalinks;
use Idno\Http\Page\LogText;
use Idno\Http\Webmention\ReceivedWebmention;
use Idno\Http\Webmention\ReceivesWebmentions;
use IdnoPlugins\StaticPages\StaticPage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * A static page takes a webmention at its own address, as a post's permalink does: the mention is added to the page, unless it comes from the page itself.
 * An address that names no static page that a visitor may read takes none.
 */
#[AsTaggedItem(index: 'IdnoPlugins\StaticPages\Pages\View')]
final class StaticPageWebmentions implements ReceivesWebmentions
{
    private const ROUTE = 'plugin_staticpages_view';

    /** @var \Closure(): LoggerInterface */
    private readonly \Closure $logger;

    /**
     * @param \Closure(): LoggerInterface $logger the site's logger, fetched when something is logged: it needs the legacy application
     */
    public function __construct(
        private readonly Permalinks $permalinks,
        #[AutowireServiceClosure(LoggerInterface::class)]
        \Closure $logger,
    )
    {
        $this->logger = $logger;
    }

    /**
     * Whether this class takes webmentions for the static page route.
     */
    public function receivesFor(string $route): bool
    {
        return $route === self::ROUTE;
    }

    /**
     * Whether a webmention aimed at this address would be taken: the page must exist and a visitor must be able to read it.
     */
    public function accepts(string $route, array $arguments): bool
    {
        if (!$this->receivesFor($route)) {
            return false;
        }
        $page = $this->pageOf($arguments);

        return $page !== null && $this->permalinks->canRead($page);
    }

    /**
     * Adds the webmention to the page, unless it comes from the page itself. Returns false when it was not taken.
     */
    public function receiveWebmention(string $route, array $arguments, ReceivedWebmention $mention): bool
    {
        if (!$this->receivesFor($route)) {
            return false;
        }
        $page = $this->pageOf($arguments);
        if ($page === null) {
            // (what the address names is the sender's: no control characters, and no more than 200 bytes, in a log line)
            ($this->logger)()->error('No object was found with ID ' . LogText::clean((string) ($arguments[0] ?? '')) . '.');

            return false;
        }
        if ($mention->source !== $mention->target && $mention->source !== $this->permalinks->objectUrl($page)) {
            return $this->permalinks->addWebmentions($page, $mention);
        }

        return true;
    }

    /**
     * @param list<string> $arguments
     */
    private function pageOf(array $arguments): ?StaticPage
    {
        $key = (string) ($arguments[0] ?? '');
        $found = in_array($key, ['', '0'], true) ? null : $this->permalinks->find($key);

        return $found instanceof StaticPage ? $found : null;
    }
}
