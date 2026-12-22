<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

/**
 * The pages in a category, as far as the category rules need them.
 */
interface CategoryPages
{
    /** Puts every page in the category `$from` into the category `$to` and saves them. */
    public function move(string $from, string $to): void;
}
