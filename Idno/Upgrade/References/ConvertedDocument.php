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
     * @param array<int|string, mixed>                       $document
     * @param list<array{field: string, value: string}>      $unresolved
     */
    public function __construct(
        public readonly array $document,
        public readonly bool $changed,
        public readonly array $unresolved,
    )
    {
    }
}
