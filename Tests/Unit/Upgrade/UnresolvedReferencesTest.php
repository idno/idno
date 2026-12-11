<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Upgrade\References\UnresolvedReferences;
use PHPUnit\Framework\TestCase;
use Tests\Storage\PrivateDatabase;

/**
 * The list of references the upgrade or the import could not convert, on the database a new SQLite site has.
 */
final class UnresolvedReferencesTest extends TestCase
{
    // Catches: the MongoDB import (which runs on SQLite too) stopping on its first reference that names no record, and two spellings of an address being listed as one.
    public function testAReferenceIsListedOnceAndTwoSpellingsAreTwoReferences(): void
    {
        $list = new UnresolvedReferences(PrivateDatabase::sqliteMemory());

        self::assertTrue($list->record('entities', 'id-1', 'owner', 'https://example.test/view/Abc'));
        self::assertFalse($list->record('entities', 'id-1', 'owner', 'https://example.test/view/Abc'), 'the same value is listed once');
        self::assertTrue($list->record('entities', 'id-1', 'owner', 'https://example.test/view/abc'), 'another spelling is another reference');
        self::assertSame(2, $list->count());
        self::assertSame(['https://example.test/view/Abc', 'https://example.test/view/abc'], array_column($list->first(10), 'value'));
    }

    // Catches: a list that shows a person's address as a line break and then another line (an injected line), or a C1 control character a terminal acts on.
    public function testWhatIsPrintedHasNoControlCharacters(): void
    {
        self::assertSame('a b c d e', UnresolvedReferences::printable("a\nb\x7fc\u{85}d\u{9f}e", 200));
        self::assertSame('caf' . "\u{e9}", UnresolvedReferences::printable("caf\u{e9}", 200), 'accented text is kept');
    }
}
