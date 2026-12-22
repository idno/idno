<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * How many posts a page lists is the `items_per_page` setting, never more than 100, whatever was stored.
 */
final class ItemsPerPageTest extends PrivateSiteTestCase
{
    /**
     * Catches: a site whose stored setting is larger than the form now allows (stored before the limit, or by code) listing every post on its home page, and
     * a stored value that is no number listing none.
     */
    public function testAStoredNumberAboveTheLimitIsReadAsTheLimit(): void
    {
        $out = $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $read = [];
        foreach ([7, '25', 100, 101, 5000, '99999999999999999999', 0, -4, 'lots'] as $stored) {
            $config->items_per_page = $stored;
            $read[] = $config->getItemsPerPage();
        }

        return $read;
        PHP);

        $this->assertSame([7, 25, 100, 100, 100, 100, 10, 10, 10], $out);
    }
}
