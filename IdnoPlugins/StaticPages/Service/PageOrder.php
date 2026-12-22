<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

/**
 * The order of the pages in a category: a page with a higher priority comes first, and a page dragged to a new place is given the priority that puts
 * it there.
 */
final class PageOrder
{
    /**
     * The priorities that change when the page at position `$from` is dropped at position `$to`.
     *
     * @param list<int> $priorities the priority of each page, in the order shown (highest first)
     * @return array<int, int> the new priority of each page whose priority changes, by position
     */
    public static function prioritiesAfterMove(array $priorities, int $from, int $to): array
    {
        $changed = [$from => $priorities[$to] + 1];
        for ($i = $to > $from ? $to : $to - 1; $i >= 0; $i--) {
            if ($i !== $from) {
                $changed[$i] = $priorities[$i] + 2;
            }
        }

        return $changed;
    }
}
