<?php

declare(strict_types=1);

namespace Idno\Queue;

/**
 * The language a queued event is handled in: the site's, whoever started the worker. What the site writes for other servers while it handles an event
 * (a check-in's text, a webmention's summary) is in the site's language, as its mail is (Idno\Legacy\LegacySiteLanguageContext is the adapter over the
 * legacy application's language service and settings).
 */
interface SiteLanguageContext
{
    /**
     * Runs $work in the site's language (the `language` setting as it is stored when the work starts, else `en_US`) and returns what it returned. The
     * language the process was in is back afterwards, whether $work returned or threw (anything thrown is thrown on).
     */
    public function run(\Closure $work): mixed;
}
