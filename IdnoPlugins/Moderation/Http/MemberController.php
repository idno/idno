<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Core\UrlValidator;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Service\Bans;
use IdnoPlugins\Moderation\Service\CaseViews;
use IdnoPlugins\Moderation\Service\Handling;
use IdnoPlugins\Moderation\Service\Members;
use IdnoPlugins\Moderation\Service\Records;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A member's moderation record, with ban and lift ban: `/admin/moderation/member/<id>`. Administrators only; an administrator does not get to look into
 * their own record. The ban rules (who may ban whom, the last administrator) are `User::ban()`'s.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class MemberController
{
    /**
     * @param PageRenderer $renderer draws the page and the redirect
     * @param Members $members finds the signed-in administrator and the member
     * @param Records $records reads the member's reports and moderation log
     * @param Handling $handling decides which members an administrator may look into
     * @param CaseViews $views turns cases, bans and log entries into what the page shows
     * @param Bans $bans bans a member and lifts a ban
     * @param TemplateTranslation $translation translates the page's messages
     * @param SessionMessages $messages leaves a message for the next page the administrator sees
     * @param SiteAddresses $addresses the site's own addresses, which the redirect is built on
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Records $records,
        private readonly Handling $handling,
        private readonly CaseViews $views,
        private readonly Bans $bans,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Shows an administrator one member's moderation record on a GET, and bans or lifts a ban on a POST. An administrator who may not look into this member's record (their own, or one they may not handle) gets a 404.
     */
    #[Route('/{lead}admin/moderation/member/{id}{slash}', name: 'member', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Admin\Member', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page, string $id): Response
    {
        $admin = $this->members->current();
        if ($admin === null || !$admin->isAdmin() || $admin->isBanned() || $admin->isClosed()) {
            return $this->renderer->denied($page);
        }
        $member = Members::find($id);
        if ($member === null || !$this->handling->canSeeMember($admin, $member)) {
            return $this->renderer->notFound($page);
        }

        if ($page->request()->isMethod('POST')) {
            return $this->change($page, $admin, $member);
        }

        $cases = array_values(array_filter(
            $this->records->casesAbout((string) $member->getID()),
            fn ($case): bool => $this->handling->canHandle($admin, $case)
        ));
        $ban = $member->getBan();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Moderation'),
            'body' => $this->renderer->templateOnACopy('moderation/admin/member', [
                'tab' => 'member',
                'open_count' => $this->records->countOpen($admin),
                'banned_count' => $this->records->countBanned(),
                'url' => $this->addresses->displayUrl() . 'admin/moderation/member/' . $member->getID(),
                'name' => strip_tags((string) $member->getTitle()),
                'handle' => (string) $member->getHandle(),
                'icon' => UrlValidator::httpUrl((string) $member->getIcon()),
                'profile' => UrlValidator::httpUrl((string) $member->getDisplayURL()),
                'since' => (int) $member->created,
                'is_admin' => !empty($member->admin),
                'is_self' => (string) $member->getID() === (string) $admin->getID(),
                'banned' => $ban !== null,
                'ban' => $ban === null ? null : $this->views->banned($member),
                'hidden' => $member->isHiddenByBan(),
                'record' => $this->records->reporterRecord((string) $member->getID(), $admin),
                'cases' => array_map(fn ($case): array => $this->views->item($case), $cases),
                'log' => $this->views->logLines($this->records->logEntries(['subject_uuid' => (string) $member->getID()], 200), true),
            ]),
        ]);
    }

    /**
     * Bans the member or lifts the ban, as the posted `action` says, leaves a message about the result, and sends the administrator back to the
     * member's record (or to the list of banned members when `back` is `banned`).
     *
     * @param PageContext $page the request being answered
     * @param \Idno\Entities\User $admin the administrator who acts
     * @param \Idno\Entities\User $member the member the action is about
     */
    private function change(PageContext $page, \Idno\Entities\User $admin, \Idno\Entities\User $member): Response
    {
        $result = match ($page->text('action')) {
            'ban' => $this->bans->ban($member, $admin, [
                'reason' => $page->text('ban_reason'),
                'hide_all' => $page->text('hide_all') !== '',
                'notify' => $page->text('notify') !== '',
            ]),
            'unban' => $this->bans->lift($member, $admin),
            default => ['ok' => false, 'message' => $this->translation->translate("That isn't something you can do here.")],
        };
        $message = htmlspecialchars($result['message'], ENT_QUOTES);
        $result['ok'] ? $this->messages->add($message) : $this->messages->addError($message);
        $base = $this->addresses->displayUrl() . 'admin/moderation/';

        return $this->renderer->redirect($page, $page->text('back') === 'banned' ? $base . '?tab=banned' : $base . 'member/' . $member->getID());
    }
}
