<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Idno\Upgrade\References\UnresolvedReferences;
use PHPUnit\Framework\TestCase;
use Tests\Storage\PrivateDatabase;

/**
 * The list of references that were not converted, on a private MySQL or MariaDB database (skips on an SQLite rig).
 */
final class UnresolvedReferencesMySqlTest extends TestCase
{
    // Catches: two references that differ only in a trailing space, or in capitals or accents, being listed as one (the column pads and folds).
    public function testValuesThatDifferOnlyInPaddingCaseOrAccentsAreListedSeparately(): void
    {
        $connection = PrivateDatabase::mysql('unresolved');
        try {
            $list = new UnresolvedReferences($connection);
            foreach (['https://example.test/view/x', 'https://example.test/view/x ', 'https://example.test/view/X', 'https://example.test/view/caf' . "\u{e9}", 'https://example.test/view/cafe'] as $value) {
                self::assertTrue($list->record('entities', 'id-1', 'owner', $value), $value);
                self::assertFalse($list->record('entities', 'id-1', 'owner', $value), 'the same value is listed once: ' . $value);
            }
            self::assertSame(5, $list->count());
        } finally {
            PrivateDatabase::drop($connection);
        }
    }
}
