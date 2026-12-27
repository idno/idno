<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Http;

use Idno\Core\UrlValidator;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Service\Members;
use IdnoPlugins\Moderation\Service\Reasons;
use IdnoPlugins\Moderation\Service\Reporting;
use IdnoPlugins\Moderation\Service\Targets;
use IdnoPlugins\Moderation\Service\Text;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The report form (`/moderation/report?type=post|comment|profile&id=...[&comment=...]`) and what it posts, for a member signed in to a browser. A
 * request made with an API key or an access token is refused: a credential for publishing must not be enough to file reports in someone's name.
 * The form token is asked for by the page's lifecycle. With `response=json` the answer is a small JSON document for the dialog the script draws.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class ReportController
{
    /**
     * Keeps the services the report form uses to find what is reported, file the report and answer.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Targets $targets,
        private readonly Reporting $reporting,
        private readonly Reasons $reasons,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Shows the report form for a post, comment or member on a GET, and files the report on a POST.
     */
    #[Route('/{lead}moderation/report{slash}', name: 'report', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Report', methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        $type = $page->text('type');
        $id = $page->text('id');
        $comment = $page->text('comment');

        if (!$page->request()->isMethod('POST')) {
            $target = $this->targets->resolve($type, $id, $comment);

            return $target === null ? $this->renderer->notFound($page) : $this->form($page, $target, '', (string) $member->getID());
        }

        $result = $this->reporting->file($member, $type, $id, $comment, $page->text('reason'), $page->text('description'));
        if ($page->text('response') === 'json') {
            $page->setCaching(['Cache-Control' => 'private, no-store']);

            return new JsonResponse(['ok' => $result['ok'], 'message' => $result['message']], $result['code']);
        }
        if ($result['ok']) {
            $this->messages->add(htmlspecialchars($result['message'] . ' ' . $this->translation->translate("A moderator will review it, and we'll email you when it has been looked at."), ENT_QUOTES));
            $address = $result['case'] !== null ? UrlValidator::httpUrl((string) ($result['case']->snapshot['url'] ?? '')) : '';

            return $this->renderer->redirect($page, $address !== '' ? $address : $this->addresses->displayUrl());
        }

        $target = $this->targets->resolve($type, $id, $comment);
        if ($target === null) {
            $this->messages->addError(htmlspecialchars($result['message'], ENT_QUOTES));

            return $this->renderer->redirect($page, $this->addresses->displayUrl());
        }
        $page->setStatus($result['code']);

        return $this->form($page, $target, $result['message'], (string) $member->getID());
    }

    /**
     * Draws the report form for what was found, with an error message when the report cannot be made (also when the target is the member's own).
     *
     * @param array<string, mixed> $target what Targets::resolve() found
     */
    private function form(PageContext $page, array $target, string $error, string $memberId): Response
    {
        $snapshot = $target['snapshot'];
        $own = $target['subject_id'] !== '' && $target['subject_id'] === $memberId;
        if ($own && $error === '') {
            $error = $this->translation->translate("You can't report yourself or something you posted.");
        }
        $name = (string) $snapshot['author_name'] !== '' ? (string) $snapshot['author_name'] : $this->translation->translate('This person');
        $heading = match ($target['type']) {
            'comment' => $this->translation->translate('Report this comment'),
            'profile' => $this->translation->translate('Report %s', [(string) $snapshot['author_name']]),
            default => $this->translation->translate('Report this post'),
        };
        $excerpt = trim(($target['type'] === 'profile' ? '' : (string) $snapshot['title'] . "\n") . (string) $snapshot['text']);
        if (mb_strlen($excerpt) > 240) {
            $excerpt = mb_substr($excerpt, 0, 240) . '…';
        }

        return $this->renderer->page($page, [
            'title' => $heading,
            'body' => $this->renderer->templateOnACopy('moderation/report', [
                'heading' => $heading,
                'error' => $error,
                'own' => $own,
                'type' => (string) $target['type'],
                'id' => (string) $target['id'],
                'comment' => (string) $target['local'],
                'name' => $name,
                'excerpt' => $excerpt,
                'back' => UrlValidator::httpUrl((string) $snapshot['url']),
                'reasons' => $this->reasons->all(),
                'reason' => $page->text('reason'),
                'description' => Text::description($page->text('description')),
                'limit' => Text::DESCRIPTION_LENGTH,
            ]),
        ], $page->status());
    }
}
