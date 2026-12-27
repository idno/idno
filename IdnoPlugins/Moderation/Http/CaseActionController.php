<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use IdnoPlugins\Moderation\Service\Decisions;
use IdnoPlugins\Moderation\Service\Handling;
use IdnoPlugins\Moderation\Service\Members;
use IdnoPlugins\Moderation\Service\Records;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An administrator acts on a case: `POST /admin/moderation/case/<id>/action` with `action` and the `revision` of the case the administrator was looking
 * at. The form token is asked for by the page's lifecycle; the administrator, and that they may handle this case, are checked here before anything
 * changes. A GET goes back to the case and changes nothing.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class CaseActionController
{
    /**
     * Keeps the services the case action uses to check the administrator, act on the case and answer.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Records $records,
        private readonly Handling $handling,
        private readonly Decisions $decisions,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Carries out an administrator's decision on a case and goes back to the case. The request names the `action` and the `revision` of the case the administrator was looking at, so a decision made on a case that has changed since is refused.
     */
    #[Route('/{lead}admin/moderation/case/{id}/action{slash}', name: 'action', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Admin\Action', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page, string $id): Response
    {
        $admin = $this->members->current();
        if ($admin === null || !$admin->isAdmin()) {
            return $this->renderer->denied($page);
        }
        $case = $this->records->load($id);
        if ($case === null || !$this->handling->canHandle($admin, $case)) {
            return $this->renderer->notFound($page);
        }
        $back = $this->addresses->displayUrl() . 'admin/moderation/case/' . $id;
        if (!$page->request()->isMethod('POST')) {
            return $this->renderer->redirect($page, $back);
        }

        $result = $this->decisions->act($case, $admin, $page->text('action'), [
            'revision' => $page->text('revision'),
            'reason' => $page->text('ban_reason'),
            'remove_content' => $page->text('remove_content') !== '',
            'hide_all' => $page->text('hide_all') !== '',
            'notify' => $page->text('notify') !== '',
            'text' => $page->text('note'),
        ]);
        $message = htmlspecialchars($result['message'], ENT_QUOTES);
        $result['ok'] ? $this->messages->add($message) : $this->messages->addError($message);

        return $this->renderer->redirect($page, $back);
    }
}
