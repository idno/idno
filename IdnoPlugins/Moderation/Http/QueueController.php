<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use IdnoPlugins\Moderation\Service\CaseViews;
use IdnoPlugins\Moderation\Service\Handling;
use IdnoPlugins\Moderation\Service\Members;
use IdnoPlugins\Moderation\Service\Records;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The moderation queue (`/admin/moderation/?tab=unresolved|resolved|banned|log`) and one case (`/admin/moderation/case/<id>`). Administrators only: a
 * member, a visitor and a signed API request are all refused before anything is read. Everything is drawn on a copy of the page's template, so the
 * reports are no variable of the page (a page's JSON prints every variable).
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class QueueController
{
    private const PER_PAGE = 30;

    private const TABS = ['unresolved', 'resolved', 'banned', 'log'];

    /** Takes the page renderer, the current member, the moderation records, the rules for who may handle a case, the case views and the translation. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Records $records,
        private readonly Handling $handling,
        private readonly CaseViews $views,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The moderation queue, in the tab the request asks for: unresolved, resolved, banned or the log.
     */
    #[Route('/{lead}admin/moderation{slash}', name: 'queue', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Admin\Queue', settingsPage: true)]
    public function queue(PageContext $page): Response
    {
        return $this->draw($page, null);
    }

    /**
     * One case's page: its reports, its history, and the actions an administrator can take. A case that does not exist, or that the administrator may not handle, is a 404.
     */
    #[Route('/{lead}admin/moderation/case/{id}{slash}', name: 'case', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Admin\Case', settingsPage: true)]
    public function case(PageContext $page, string $id): Response
    {
        return $this->draw($page, $id);
    }

    /** Draws the queue in its tab, or one case: refuses anyone but an administrator, answers 404 for a case that is missing or that this administrator may not handle. */
    private function draw(PageContext $page, ?string $caseId): Response
    {
        $admin = $this->members->current();
        if ($admin === null || !$admin->isAdmin()) {
            return $this->renderer->denied($page);
        }

        $case = null;
        if ($caseId !== null) {
            $case = $this->records->load($caseId);
            if ($case === null || !$this->handling->canHandle($admin, $case)) {
                return $this->renderer->notFound($page);
            }
        }

        $tab = $page->text('tab');
        if ($case !== null) {
            $tab = $case->isOpen() ? 'unresolved' : 'resolved';
        } elseif (!in_array($tab, self::TABS, true)) {
            $tab = 'unresolved';
        }

        $offset = max(0, (int) $page->text('offset'));
        $vars = [
            'tab' => $tab,
            'open_count' => $this->records->countOpen($admin),
            'banned_count' => $this->records->countBanned(),
            'offset' => $offset,
            'per_page' => self::PER_PAGE,
            'cases' => [],
            'banned' => [],
            'entries' => [],
            'total' => 0,
            'case' => null,
        ];
        switch ($tab) {
            case 'unresolved':
                $open = $this->records->cases(ModerationCase::OPEN, $admin);
                $vars['total'] = count($open);
                $vars['cases'] = $this->items(array_slice($open, $offset, self::PER_PAGE), $case);
                break;
            case 'resolved':
                $resolved = $this->records->cases(ModerationCase::RESOLVED, $admin);
                $vars['total'] = count($resolved);
                $vars['cases'] = $this->items(array_slice($resolved, $offset, self::PER_PAGE), $case);
                break;
            case 'banned':
                $vars['total'] = $vars['banned_count'];
                $vars['banned'] = array_map($this->views->banned(...), $this->records->bannedMembers(self::PER_PAGE, $offset));
                break;
            case 'log':
                // Nothing about a case this administrator must not see
                $entries = array_values(array_filter(
                    $this->records->logEntries([], 1000),
                    static fn ($entry): bool => empty($entry->subject_uuid) || (string) $entry->subject_uuid !== (string) $admin->getID()
                ));
                $vars['total'] = count($entries);
                $vars['entries'] = $this->views->logLines(array_slice($entries, $offset, self::PER_PAGE), true);
                break;
        }
        if ($case !== null) {
            $vars['case'] = $this->views->detail($case, $admin);
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Moderation'),
            'body' => $this->renderer->templateOnACopy('moderation/admin/queue', $vars),
        ]);
    }

    /**
     * The list entries of the cases, as the template reads them.
     *
     * @param list<ModerationCase> $cases The cases to list
     * @param ModerationCase|null $current The case whose page is shown, if any, so that its entry can be marked
     * @return list<array<string, mixed>> One entry for each case, in the order given
     */
    private function items(array $cases, ?ModerationCase $current): array
    {
        return array_map(fn (ModerationCase $case): array => $this->views->item($case, $current), $cases);
    }
}
