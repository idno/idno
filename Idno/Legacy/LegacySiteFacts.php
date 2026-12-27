<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Config;
use Idno\Core\Version;
use Idno\Entities\User;
use Idno\Portability\SiteFacts;

/**
 * Gives the import and export services the facts about the site they need: its addresses, title, version, temporary directory, download limit and
 * content types, all read from the legacy settings.
 */
final class LegacySiteFacts implements SiteFacts
{
    /** The default for `webservice_max_download`, 10 MB, which `Idno\Core\Webservice` uses too. */
    private const DEFAULT_MAX_DOWNLOAD = 10 * 1024 * 1024;

    /**
     * @param Config $config The legacy configuration object the facts are read from
     */
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * The site's configured address.
     */
    public function url(): string
    {
        return $this->config->getURL();
    }

    /**
     * The site's address as the visitor reached it.
     */
    public function displayUrl(): string
    {
        return $this->config->getDisplayURL();
    }

    /**
     * The site's title.
     */
    public function title(): string
    {
        return (string) $this->config->getTitle();
    }

    /**
     * The site's description.
     */
    public function description(): string
    {
        return (string) $this->config->getDescription();
    }

    /**
     * The host name that files are kept under (`Config::pathHost()`).
     */
    public function pathHost(): string
    {
        return (string) $this->config->pathHost();
    }

    /**
     * The `host` setting of the configuration.
     */
    public function host(): string
    {
        return (string) $this->config->host;
    }

    /**
     * The installed version of Idno.
     */
    public function version(): string
    {
        return (string) Version::version();
    }

    /**
     * The installed build of Idno.
     */
    public function build(): string
    {
        return (string) Version::build();
    }

    /**
     * The folder for temporary files, without a trailing slash.
     */
    public function temporaryDirectory(): string
    {
        return rtrim((string) $this->config->getTempDir(), '/\\ ');
    }

    /**
     * The most bytes a download may be: the `webservice_max_download` setting, or 10 MB when it is not set.
     */
    public function maxDownloadBytes(): int
    {
        $limit = (int) ($this->config->webservice_max_download ?? 0);

        return $limit > 0 ? $limit : self::DEFAULT_MAX_DOWNLOAD;
    }

    /**
     * The entity classes of every registered content type.
     */
    public function contentTypeClasses(): array
    {
        return array_values(array_map('strval', \Idno\Common\ContentType::getRegisteredClasses()));
    }

    /**
     * Whether the member with this id is an administrator. False for an empty or unknown id.
     */
    public function isAdministrator(string $userId): bool
    {
        if ($userId === '') {
            return false;
        }
        $user = User::getByID($userId);

        return $user instanceof User && $user->isAdmin();
    }

    /**
     * Marks the current page as a permalink page, so that what is drawn next is drawn as a post's own page.
     */
    public function prepareToDraw(): void
    {
        $page = \Idno\Core\Idno::site()->currentPage();
        if (!empty($page)) {
            $page->setPermalink(true);
        }
    }
}
