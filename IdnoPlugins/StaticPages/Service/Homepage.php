<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

use Idno\Config\SiteSettings;

/**
 * Which static page, if any, is the site's home page: the `homepage` entry of the `staticPages` setting (which also holds the categories).
 */
final class Homepage
{
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /** The id (or slug) of the page that is the home page, or '' when none is. */
    public function currentId(): string
    {
        $stored = $this->settings->get('staticPages');

        return is_array($stored) && is_string($stored['homepage'] ?? null) ? $stored['homepage'] : '';
    }

    /** @return bool false when the setting is fixed by the site's configuration */
    public function set(string $id): bool
    {
        return $this->store($id);
    }

    /** @return bool false when the setting is fixed by the site's configuration */
    public function clear(): bool
    {
        return $this->store(null);
    }

    private function store(?string $id): bool
    {
        if ($this->settings->isOverridden('staticPages')) {
            return false;
        }
        $stored = $this->settings->get('staticPages');
        $stored = is_array($stored) ? $stored : [];
        if ($id === null) {
            unset($stored['homepage']);
        } else {
            $stored['homepage'] = $id;
        }
        $this->settings->set('staticPages', $stored);
        $this->settings->save();

        return true;
    }
}
