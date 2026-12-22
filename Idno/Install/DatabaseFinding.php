<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Translation\Message;

/**
 * What a database chosen for a new installation already holds.
 */
final class DatabaseFinding
{
    /** No Idno tables: a new site. (Another application's tables do not count.) */
    public const EMPTY = 'empty';
    /** An Idno site of this version's kind (its tables exist; they may need an upgrade). */
    public const IDNO = 'idno';
    /** An Idno 1.x site, which the upgrade copies into new tables. */
    public const IDNO_ONE_X = 'idno 1.x';
    /** A database Idno cannot start on; `message` says why (the upgrade's own words, which are English). */
    public const REFUSED = 'refused';

    /**
     * @param string   $kind    one of the constants above
     * @param ?Message $message why the database was refused (for REFUSED)
     */
    public function __construct(public readonly string $kind, public readonly ?Message $message = null)
    {
    }

    /**
     * Whether the database already holds a site, new or from 1.x, so that choosing it keeps that site.
     */
    public function holdsASite(): bool
    {
        return $this->kind === self::IDNO || $this->kind === self::IDNO_ONE_X;
    }
}
