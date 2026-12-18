<?php

declare(strict_types=1);

namespace Idno\Legacy\Placeholder;

/**
 * What the legacy route table holds for the page of one annotation (and the list of a post's): the patterns are registered in the table as any
 * legacy page's are, with this class in place of a page class. It is the placeholder of ONE page, because it names the
 * controller action that serves it (`ACTION`, or `null` when none does): `Idno\Legacy\LegacyRoutedPages` serves a request the legacy router
 * would have given to this class with that action. It serves nothing of its own: it is no `Page` and has no method, so a request the router dispatches
 * to it (a method the action does not take) is the router's 404, as for `Idno\Legacy\ControllerRoute`.
 */
final class AnnotationView
{
    /**
     * @var array{0: class-string, 1: string}|null
     */
    public const ACTION = [\Idno\Http\Controller\AnnotationController::class, 'show'];
}
