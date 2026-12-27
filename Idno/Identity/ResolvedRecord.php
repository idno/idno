<?php

declare(strict_types=1);

namespace Idno\Identity;

/**
 * The record an address names: its `_id`, and what kind of record it is (`entity`: a post, a member or anything else in the entity store; `file`: a stored file).
 * A value object, not a service.
 */
final class ResolvedRecord
{
    public const ENTITY = 'entity';

    public const FILE = 'file';

    /**
     * Holds the record id and its kind.
     *
     * @param string $kind `ResolvedRecord::ENTITY` or `ResolvedRecord::FILE`
     */
    public function __construct(public readonly string $id, public readonly string $kind)
    {
    }
}
