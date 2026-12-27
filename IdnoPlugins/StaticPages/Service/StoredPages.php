<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

use IdnoPlugins\StaticPages\StaticPage;

/**
 * The stored static pages, as the administration needs them.
 */
final class StoredPages implements CategoryPages
{
    /**
     * The page with this id, or null when there is none (or the id is no text, which finds nothing).
     */
    public function find(mixed $id): ?StaticPage
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        $page = StaticPage::getByID($id);

        return $page instanceof StaticPage ? $page : null;
    }

    /** Whether there is a page the viewer may read. */
    public function any(): bool
    {
        $pages = StaticPage::get([], [], 1);

        return is_array($pages) && $pages !== [];
    }

    /**
     * Every page, read once, grouped by its category as the list reads it (without the spaces around the name: a page filed under a padded name, as an
     * older rename stored it, is in the category) and in the order they are shown: the highest priority first.
     *
     * @return array<string, list<StaticPage>> Each category's name, trimmed => its pages, highest priority first; categories in the order the first page of each was found
     */
    public function byCategory(): array
    {
        $pages = StaticPage::get([], [], PHP_INT_MAX);
        $groups = [];
        foreach (is_array($pages) ? $pages : [] as $page) {
            if ($page instanceof StaticPage) {
                $groups[trim((string) $page->category)][] = $page;
            }
        }
        foreach ($groups as $name => $group) {
            usort($group, static fn (StaticPage $left, StaticPage $right): int => $right->getPriority() - $left->getPriority());
            $groups[$name] = $group;
        }

        return $groups;
    }

    /**
     * The pages in a category, in the order they are shown: the highest priority first.
     *
     * @param string $category The category's name; spaces around it are ignored
     *
     * @return list<StaticPage> The category's pages, highest priority first; empty when there are none
     */
    public function inCategory(string $category): array
    {
        return $this->byCategory()[trim($category)] ?? [];
    }

    /**
     * Moves every page of one category into another, for when a category is deleted or renamed.
     */
    public function move(string $from, string $to): void
    {
        foreach ($this->inCategory($from) as $page) {
            $page->category = $to;
            $page->save();
        }
    }

    /**
     * Drops a page at a position in its category, and gives the pages above it the priorities that keep it there.
     *
     * @return bool false when the page is not in its category's list or the position is outside it
     */
    public function reorder(StaticPage $page, int $position): bool
    {
        $pages = $this->inCategory((string) $page->category);
        $from = null;
        foreach ($pages as $index => $other) {
            if ($other->getID() === $page->getID()) {
                $from = $index;
            }
        }
        if ($from === null || $position < 0 || $position >= count($pages)) {
            return false;
        }
        $changed = PageOrder::prioritiesAfterMove(array_map(static fn (StaticPage $other): int => (int) $other->getPriority(), $pages), $from, $position);
        foreach ($changed as $index => $priority) {
            $pages[$index]->priority = $priority;
            $pages[$index]->save();
        }

        return true;
    }
}
