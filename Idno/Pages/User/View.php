<?php

declare(strict_types=1);

namespace Idno\Pages\User;

/**
 * The name core registers a member's profile patterns under (`/profile/<handle>`, its streams, `/actor/<handle>`). It is no page: it names the action that
 * serves the address (`ACTION`, which `Idno\Legacy\LegacyRoutedPages` routes the request to).
 *
 * Not final, so that a 1.x plugin's class that extends it still loads; such a subclass names no action and serves nothing.
 */
class View
{
    /** The action that serves a member's profile */
    public const ACTION = [\Idno\Http\Controller\ProfileController::class, 'view'];
}
