<?php

declare(strict_types=1);

namespace Idno\Storage;

/**
 * RecordDefaults with fixed values, for tests: a given site URL and site id, and ids that are
 * UUID-shaped strings counted up from 1 (or whatever the given generator returns).
 *
 * A value/helper class, not a container service (see config/services.php).
 */
final class FixedRecordDefaults implements RecordDefaults
{
    private int $counter = 0;

    /**
     * Takes the site's URL, its id, and optionally a function that makes the ids.
     *
     * @param (\Closure(): string)|null $idGenerator replaces the counter when given
     */
    public function __construct(
        private readonly string $siteUrl = 'http://example.test/',
        private readonly ?string $siteId = 'fixed-site',
        private readonly ?\Closure $idGenerator = null,
    )
    {
    }

    /** A new record id: the generator's answer, or the next number of the counter in a UUID-shaped string. */
    public function generateId(): string
    {
        if ($this->idGenerator !== null) {
            return ($this->idGenerator)();
        }

        return sprintf('00000000-0000-4000-8000-%012d', ++$this->counter);
    }

    /** The site's base URL the defaults were built with. */
    public function siteUrl(): string
    {
        return $this->siteUrl;
    }

    /** The id of the site the defaults were built with; null for no site. */
    public function currentSiteId(): ?string
    {
        return $this->siteId;
    }
}
