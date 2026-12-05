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

    /**
     * The pages in a category, in the order they are shown: the highest priority first.
     *
     * @return list<StaticPage>
     */
    public function inCategory(string $category): array
    {
        // Every page is read and its category compared without the spaces around it: a page filed under a padded name (an older rename) is in the category
        $pages = StaticPage::get([], [], PHP_INT_MAX);
        if (!is_array($pages)) {
            return [];
        }
        $pages = array_values(array_filter($pages, static fn (mixed $page): bool => $page instanceof StaticPage && Categories::isIn($page->category, $category)));
        usort($pages, static fn (StaticPage $left, StaticPage $right): int => $right->getPriority() - $left->getPriority());

        return $pages;
    }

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
