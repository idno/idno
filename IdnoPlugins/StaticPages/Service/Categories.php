<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

use Idno\Config\SiteSettings;

/**
 * The static pages' categories: a list of names the administrator keeps, stored one to a line in the `staticPages` setting, which also holds the
 * home page. A page names its category; a page whose category is not in the list (or that chose none) is under "No Category".
 */
final class Categories
{
    public const NONE = 'No Category';

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly CategoryPages $pages,
    )
    {
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        $stored = $this->settings->get('staticPages');
        $text = is_array($stored) && is_string($stored['categories'] ?? null) ? $stored['categories'] : '';

        return array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $text))), static fn (string $name): bool => $name !== ''));
    }

    /**
     * Adds a category at the end of the list. Adding one that is there is no error and changes nothing.
     *
     * @return bool false when the name is refused (blank, or with a line break in it) or the setting is fixed by the site's configuration
     */
    public function add(string $name): bool
    {
        $name = trim($name);
        if (!self::isName($name)) {
            return false;
        }
        $names = $this->all();
        if (in_array($name, $names, true)) {
            return true;
        }
        $names[] = $name;

        return $this->store($names);
    }

    /**
     * Renames a category in place and moves its pages to the new name.
     *
     * @return bool false when there is no such category, the new name is refused or taken, or the setting is fixed by the site's configuration
     */
    public function rename(string $from, string $to): bool
    {
        $to = trim($to);
        $names = $this->all();
        $key = array_search($from, $names, true);
        if ($key === false || !self::isName($to) || in_array($to, $names, true) || $this->isFixed()) {
            return false;
        }
        $this->pages->move($from, $to);
        $names[$key] = $to;

        return $this->store($names);
    }

    /**
     * Removes a category. Its pages are kept, and are under "No Category".
     *
     * @return bool false when there is no such category or the setting is fixed by the site's configuration
     */
    public function remove(string $name): bool
    {
        $names = $this->all();
        $key = array_search($name, $names, true);
        if ($key === false || $this->isFixed()) {
            return false;
        }
        $this->pages->move($name, self::NONE);
        unset($names[$key]);

        return $this->store(array_values($names));
    }

    /**
     * Puts a category at a position in the list (0 is the first).
     *
     * @return bool false when there is no such category, the position is outside the list, or the setting is fixed by the site's configuration
     */
    public function move(string $name, int $position): bool
    {
        $names = $this->all();
        $old = array_search($name, $names, true);
        if ($old === false || $position < 0 || $position >= count($names)) {
            return false;
        }
        array_splice($names, $old, 1);
        array_splice($names, $position, 0, [$name]);

        return $this->store($names);
    }

    /**
     * Replaces the list with these names (what an import or an older save gave, in one text or a list).
     *
     * @param list<string> $names
     */
    public function replace(array $names): bool
    {
        $clean = [];
        foreach ($names as $name) {
            $name = trim($name);
            if (self::isName($name) && !in_array($name, $clean, true)) {
                $clean[] = $name;
            }
        }

        return $this->store($clean);
    }

    private static function isName(string $name): bool
    {
        return $name !== '' && !str_contains($name, "\n") && !str_contains($name, "\r");
    }

    private function isFixed(): bool
    {
        return $this->settings->isOverridden('staticPages');
    }

    /**
     * @param list<string> $names
     */
    private function store(array $names): bool
    {
        if ($this->isFixed()) {
            return false;
        }
        $stored = $this->settings->get('staticPages');
        $stored = is_array($stored) ? $stored : [];
        $stored['categories'] = implode("\n", $names);
        $this->settings->set('staticPages', $stored);
        $this->settings->save();

        return true;
    }
}
