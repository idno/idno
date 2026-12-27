<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\Members;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's Users page, with the members of the site, the invitations waiting, the usernames kept back for deleted accounts and the blocked
 * addresses and what an administrator does there, and the user search its script asks. The class asks for an administrator, and a POST for the form token,
 * before an action runs, so nothing here checks who is asking (a browser session: a signed API request is never one). The page is a settings page, so its
 * Markdown form is a title and one line and a JSONP request is answered as HTML. The page that reads and the form that acts are two actions on one address,
 * the one that reads declared first. The search is at `/search/users/`, not under `/admin`, so the gate test names it, and it is a settings page for what
 * that means (a JSONP request is the HTML settings shell, never a script); a request that names no type is answered as JSON.
 *
 * A POST does one thing, named by `action` (and, for a member, by the `user` field: the member's record id, never an address) (an action nobody knows changes nothing), and sends the administrator back to the page, where the message it
 * left is shown. Every field is read as text: a field sent as an array is an empty one. The refusals that keep the site from being left without an
 * administrator (nobody takes away or deletes their own account, nobody the last administrator's) are the site's, asked in `Members`; giving rights needs
 * nothing more than the form token. A message is markup, so whatever a person supplied (a name, a username, an address) is escaped where it is added.
 *
 * The search (`search()`, what the page's own script asks for the list it shows) answers JSON: how many members match and their rows, drawn with the controls
 * of an administrator and each member's email address, so it is for administrators only (the class asks for one). A sort or an order the page does not
 * have is a 400 with a JSON error, never an exception: nothing about the request is reported as a failure of the site.
 *
 * What the page asks the site is the interface `Members`, so the controller is built and tested without the legacy application.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class UsersController
{
    /** The most rows the search answers with at once. */
    private const MAX_ROWS = 100;

    /**
     * Keeps the services the member administration page uses.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly Security $security,
    )
    {
    }

    /**
     * The page: a page of the members, and the rest of what an administrator manages.
     *
     * @param PageContext $page The request's context; its inputs `offset`, `limit` and `reserved_offset` choose the page of members
     * @return Response The Users page
     */
    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true)]
    public function list(PageContext $page): Response
    {
        $offset = max(0, (int) $page->text('offset'));
        $limit = (int) $page->text('limit');
        $limit = $limit > 0 ? min($limit, self::MAX_ROWS) : self::MAX_ROWS;
        $reservedOffset = max(0, (int) $page->text('reserved_offset'));

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('User Management'),
            'body' => $this->renderer->template('admin/users', $this->members->listing($limit, $offset, $reservedOffset)),
        ]);
    }

    /**
     * The members that match `query` (a name, or an email address), a page of them, as `{count, rendered}`.
     *
     * @param PageContext $page The request's context; its inputs `query`, `sort`, `order`, `limit`, `offset` and `template` choose what is searched and how it is drawn
     * @return Response The matching members as JSON, or a 400 JSON error for a sort or order the page does not have
     */
    #[Route('/{lead}search/users{slash}', name: 'idno_search_users', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Search\User', settingsPage: true, defaultType: 'json')]
    public function search(PageContext $page): Response
    {
        $sort = $this->field($page, 'sort', 'created');
        if ($sort !== 'created' && $sort !== 'name') {
            return $this->refused($this->translation->translate('Invalid sort type %s', [self::shortened($sort)]));
        }
        $order = $this->field($page, 'order', 'desc');
        if ($order !== 'asc' && $order !== 'desc') {
            return $this->refused($this->translation->translate('Invalid sort order %s', [self::shortened($order)]));
        }
        // a page of at most 100 rows: a number above that is cut to it, and nothing, a number below one or text is a full page
        $limit = (int) $page->text('limit');
        $limit = $limit > 0 ? min($limit, self::MAX_ROWS) : self::MAX_ROWS;

        // (written as the page always wrote it, with no escapes of `<`, `>`, `&` and quotes: the type is JSON and `nosniff` is sent, so it is never read as markup)
        $found = $this->members->search(
            trim($page->text('query')),
            $limit,
            max(0, (int) $page->text('offset')),
            $sort,
            $order,
            $this->field($page, 'template', 'forms/components/usersearch/user'),
        );

        // (the options come first: a name that is not UTF-8 shows a replacement character and never fails the answer)
        return (new JsonResponse(null, 200, ['X-Content-Type-Options' => 'nosniff']))->setEncodingOptions(JSON_INVALID_UTF8_SUBSTITUTE)->setData($found);
    }

    /**
     * The administrator who is signed in, as the firewall knows them (never from the request: the class asks for an administrator's browser session).
     *
     * @return string The record id of the administrator, or an empty string when the firewall knows nobody
     */
    private function actingMember(): string
    {
        return (string) $this->security->getUser()?->getUserIdentifier();
    }

    /**
     * A field of the request as text, or the default when the request has none.
     *
     * @param PageContext $page The request's context
     * @param string $name The input's name
     * @param string $default What to return when the request has no such input
     * @return string The input as text, or the default when it is missing
     */
    private function field(PageContext $page, string $name, string $default): string
    {
        return $page->input($name) === null ? $default : $page->text($name);
    }

    /**
     * The JSON answer for a request that cannot be done: an `invalid_request` error with the message and status 400.
     */
    private function refused(string $message): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_request', 'message' => $message], 400, ['X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * What a request supplied, cut short for an answer that repeats it.
     *
     * @param string $value The text a request supplied
     * @return string The text, cut to 40 characters and ended with `...` when it was longer
     */
    private static function shortened(string $value): string
    {
        return mb_strlen($value) > 40 ? mb_substr($value, 0, 40) . '...' : $value;
    }

    /**
     * Does what the form asks, and goes back to the page.
     *
     * @param PageContext $page The request's context; its `action` input names what to do and the other fields give what it needs
     * @return Response A redirect to the Users page
     */
    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true, methods: ['POST'])]
    public function act(PageContext $page): Response
    {
        match ($page->text('action')) {
            'add_rights' => $this->addRights($page->text('user')),
            'remove_rights' => $this->removeRights($page->text('user')),
            'delete' => $this->deleteMember($page->text('user')),
            'release_handle' => $this->releaseHandle(trim($page->text('handle'))),
            'invite_users' => $this->members->invite(
                $page->text('invitation_emails'),
                $page->text('invitation_role') === Members::ROLE_ADMIN ? Members::ROLE_ADMIN : Members::ROLE_MEMBER,
                (bool) $page->text('confirm_admin'),
            ),
            'remove_invitation' => $this->withdraw($page->text('invitation_id')),
            'resend_invitation' => $this->resend($page->text('invitation_id')),
            'block_emails' => $this->blocked($this->members->blockEmails($page->text('blocked_emails')), 'blocked'),
            'unblock_emails' => $this->blocked($this->members->unblockEmails($page->text('blocked_emails')), 'unblocked'),
            default => null,
        };

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/users');
    }

    /**
     * Makes the member with this record id an administrator and tells the administrator who it was.
     */
    private function addRights(string $id): void
    {
        $name = $this->members->grantAdmin($id);
        if ($name !== null) {
            $this->messages->add($this->escaped('%s was given administration rights.', [$name]));
        }
    }

    /**
     * Takes administration rights from the member with this record id (never from the administrator asking) and says who lost them.
     */
    private function removeRights(string $id): void
    {
        $name = $this->members->revokeAdmin($id, $this->actingMember());
        if ($name !== null) {
            $this->messages->add($this->escaped('%s was stripped of their administration rights.', [$name]));
        }
    }

    /**
     * Removes the member with this record id (never the administrator asking) and says who was removed.
     */
    private function deleteMember(string $id): void
    {
        $name = $this->members->delete($id, $this->actingMember());
        if ($name !== null) {
            $this->messages->add($this->escaped('%s was removed from your site.', [$name]));
        }
    }

    /**
     * Lets a username that a removed member held be registered again, when it was held.
     */
    private function releaseHandle(string $handle): void
    {
        if ($handle !== '' && $this->members->releaseHandle($handle)) {
            $this->messages->add($this->escaped('The username %s can be registered again.', [$handle]));
        }
    }

    /**
     * An invitation is named by an id of letters, digits and hyphens: any other value is no invitation.
     *
     * @param string $id The invitation id a request supplied
     * @return bool True when the id is made only of letters, digits and hyphens
     */
    private function isInvitationId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9-]+$/', $id) === 1;
    }

    /**
     * Withdraws the invitation with this id, so its link stops working, and says whom it was for.
     */
    private function withdraw(string $id): void
    {
        if (!$this->isInvitationId($id)) {
            return;
        }
        $address = $this->members->withdrawInvitation($id);
        if ($address !== null) {
            $this->messages->add($this->escaped('The invitation for %s was withdrawn. Its link no longer works.', [$address]));
        }
    }

    /**
     * Sends the invitation with this id again.
     */
    private function resend(string $id): void
    {
        if ($this->isInvitationId($id)) {
            $this->members->resendInvitation($id);
        }
    }

    /**
     * What a block or an unblock did: how many addresses it found.
     *
     * @param int $count How many addresses the block or unblock found
     * @param string $what `blocked` or `unblocked`, which picks the wording of the message
     */
    private function blocked(int $count, string $what): void
    {
        if ($count === 0) {
            $this->messages->add($this->translation->translate('No email addresses were found.'));

            return;
        }
        $text = $what === 'blocked'
            ? $this->translation->plural('The email address was blocked.', '%d emails were blocked.', $count)
            : $this->translation->plural('The email address was unblocked.', '%d emails were unblocked.', $count);
        $this->messages->add(htmlentities($text, ENT_QUOTES, 'UTF-8'));
    }

    /**
     * A translated sentence with values in it, as markup: whatever a person supplied is escaped.
     *
     * @param string $text The English sentence to translate, with its placeholders
     * @param list<string|int> $values what the translated sentence's placeholders are filled with, in order
     * @return string The translated sentence as markup, with the values escaped
     */
    private function escaped(#[TranslatedText] string $text, array $values): string
    {
        return htmlentities($this->translation->translate($text, $values), ENT_QUOTES, 'UTF-8');
    }
}
