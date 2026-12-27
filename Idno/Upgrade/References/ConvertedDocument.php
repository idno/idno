<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

/**
 * A document after DocumentReferences::convert(): the document, whether anything in it changed, and the references that name no record (or one of the wrong
 * kind), each left exactly as it was.
 */
final class ConvertedDocument
{
    /**
     * Holds the result of converting one document.
     *
     * @param array<int|string, mixed>                       $document   the document with its references replaced by record ids
     * @param list<array{field: string, value: string}>      $unresolved the references that name no record of the wanted kind, with the field each was in
     */
    public function __construct(
        public readonly array $document,
        public readonly bool $changed,
        public readonly array $unresolved,
    )
    {
    }
}
