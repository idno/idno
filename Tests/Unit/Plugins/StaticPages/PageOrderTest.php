<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\StaticPages;

use IdnoPlugins\StaticPages\Service\PageOrder;
use PHPUnit\Framework\TestCase;

/** How the priorities of static pages are laid out when a page is dragged from one place in the list to another. */
final class PageOrderTest extends TestCase
{
    /**
     * The order a list shows after a move: the new priorities laid over the old, highest first.
     *
     * @param list<int> $priorities The pages' priorities as listed, from the top of the list down.
     * @return list<int> the old positions, in the order they now show
     */
    private static function shown(array $priorities, int $from, int $to): array
    {
        $new = PageOrder::prioritiesAfterMove($priorities, $from, $to) + $priorities;
        $positions = array_keys($priorities);
        usort($positions, static fn (int $a, int $b): int => $new[$b] <=> $new[$a]);

        return $positions;
    }

    /**
     * Catches: a dragged page landing next to the place it was dropped (above or below), in either direction.
     */
    public function testAPageEndsUpWhereItWasDropped(): void
    {
        $this->assertSame([1, 2, 0, 3], self::shown([30, 20, 10, 0], 0, 2));
        $this->assertSame([0, 3, 1, 2], self::shown([30, 20, 10, 0], 3, 1));
        $this->assertSame([3, 0, 1, 2], self::shown([30, 20, 10, 0], 3, 0));
        $this->assertSame([1, 2, 3, 0], self::shown([30, 20, 10, 0], 0, 3));
    }

    /**
     * Catches: pages that were never ordered (all priority 0, as new pages are) not being movable: the drop would change nothing.
     */
    public function testPagesThatWereNeverOrderedCanBeMoved(): void
    {
        $this->assertSame([1, 2, 0, 3], self::shown([0, 0, 0, 0], 0, 2));
        $this->assertSame([0, 3, 1, 2], self::shown([0, 0, 0, 0], 3, 1));
    }
}
