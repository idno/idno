<?php

declare(strict_types=1);

namespace Tests\Support;

use Idno\Translation\CatalogueLoader;
use PHPUnit\Framework\TestListener;
use PHPUnit\Framework\TestListenerDefaultImplementation;
use PHPUnit\Framework\TestSuite;

/**
 * Tells `MemoryGuard` where each test class begins and ends. A PHPUnit 9 test hook runs after the class's
 * `setUpBeforeClass()` and so cannot see what that allocates; the suite events of the class bracket
 * `setUpBeforeClass()` and `tearDownAfterClass()`. Listed in `phpunit.xml` under `<listeners>`.
 */
final class MemoryGuardListener implements TestListener
{
    use TestListenerDefaultImplementation;

    /**
     * Tells the memory guard which suite has started.
     */
    public function startTestSuite(TestSuite $suite): void
    {
        MemoryGuard::suiteStarted($suite->getName());
    }

    /**
     * Drops the parsed translation catalogues so they do not pile up over the run, and tells the memory guard the suite has ended.
     */
    public function endTestSuite(TestSuite $suite): void
    {
        // parsed catalogues do not pile up over the run: a class that needs one reads it again
        CatalogueLoader::forget();
        MemoryGuard::suiteEnded($suite->getName());
    }
}
