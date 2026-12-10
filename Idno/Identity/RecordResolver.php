<?php

declare(strict_types=1);

namespace Idno\Identity;

/**
 * The one place that answers "which of this site's records does this address name?".
 *
 * An address names a record of the site when it is on one of the site's addresses (its own, or one it was served at before: `SiteAddresses`) and is the
 * address the site gives that record (a post's permalink or `/view/<id>`, its short link, a member's profile or actor address, a file's address), or when it
 * is the public id the site published for the record when it was made (`PublicIds`). An address on any other host names nothing, whatever its path.
 *
 * The answer does not depend on who asks: a record the asker may not read is still the record the address names. A caller then loads the record by the id
 * it was given, through the finder that checks access, and answers as it always did for a record it may not read.
 */
interface RecordResolver
{
    /**
     * The record the address names, or null when it names none: empty, longer than 2048 bytes, not an http or https address, not one of this site's, or
     * naming nothing the site has.
     */
    public function resolve(string $address): ?ResolvedRecord;

    /**
     * Whether the address is on one of the site's addresses, in either scheme, under the path the site is served from. It says nothing about whether the
     * site has anything there.
     */
    public function isLocalAddress(string $address): bool;
}
