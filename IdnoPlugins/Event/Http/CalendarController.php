<?php

declare(strict_types=1);

namespace IdnoPlugins\Event\Http;

use Idno\Http\Controller\Permalink\Permalinks;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use IdnoPlugins\Event\Event;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An event as a calendar file: what "Add to calendar" gives Apple Calendar and any other calendar that opens an iCalendar file.
 * Only an event the viewer may read has one; anything else is the site's missing page.
 */
#[AsController]
final class CalendarController
{
    /**
     * Takes what draws pages and what finds an event by its id and checks who may read it.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Permalinks $permalinks,
    )
    {
    }

    /**
     * The event as an iCalendar file to download; the site's missing page when the event does not exist, the viewer may not read it, or it has no calendar form.
     */
    #[Route('/{lead}calendar/event/{id}.ics{slash}', name: 'ics', requirements: ['lead' => '/?', 'id' => '[A-Za-z0-9\-]+', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Event\Pages\Calendar', methods: ['GET'])]
    public function file(PageContext $page, string $id): Response
    {
        $event = $this->permalinks->find($id);
        if (!$event instanceof Event || !$this->permalinks->canRead($event)) {
            return $this->renderer->notFound($page);
        }
        $calendar = $event->asICalendar();
        if ($calendar === null) {
            return $this->renderer->notFound($page);
        }

        return new Response($calendar, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="event.ics"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
