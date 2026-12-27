<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Http;

use Idno\Core\ExceptionMessage;
use Idno\Http\Page\LogText;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Atmosphere\Main;
use IdnoPlugins\Atmosphere\Service\Backfill;
use IdnoPlugins\Atmosphere\Service\Connection;
use IdnoPlugins\Atmosphere\Service\Members;
use IdnoPlugins\Atmosphere\Service\SyncSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A member's connection to their AT Protocol account, in their account settings (`/account/settings/atmosphere/`): the page that says whether they
 * are connected (and whether the last attempt to write to their account failed), the connect form it posts, where their own server sends the
 * browser back to (`callback`), disconnecting and syncing older posts. They are account pages: a signed API request never reaches them, because
 * what they hold is a credential. The form token is asked for by each page's lifecycle; the return from the member's server is a GET that changes
 * nothing unless it carries the `state` this browser's session left with.
 *
 * Messages are markup: what a person, a remote server or an exception supplied is escaped (`Main::sessionMessage()`), the rest is the site's own text.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class AccountController
{
    /** A remote server's explanation of a refusal is shown cut to this many characters */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly SyncSettings $settings,
        private readonly Connection $connection,
        private readonly Backfill $backfill,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * The member's connection page. A GET shows whether they are connected, and a POST starts the connection by sending the browser to the member's own server to approve it.
     */
    #[Route('/{lead}account/settings/atmosphere{slash}', name: 'account', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\UserSettings', accountPage: true, methods: ['GET', 'POST'])]
    public function settings(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        if ($page->request()->isMethod('POST')) {
            return $this->connect($page);
        }

        $session = Main::getATProtoSessionForUser($member);
        $connected = Main::isUserConnected($member);

        // The settings are drawn on a copy of the template: the connection's details are no variable of a page, whose JSON output prints every one
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Atmosphere'),
            'body' => $this->renderer->templateOnACopy('atmosphere/account/settings', [
                'connected' => $connected,
                'sync_enabled' => $this->settings->enabled(),
                'did' => is_string($session['did'] ?? null) ? $session['did'] : '',
                'pds' => is_string($session['pds'] ?? null) ? $session['pds'] : '',
                'bluesky' => Main::postsToBluesky($member),
                'failure' => $connected ? Main::getSyncFailure($member) : null,
            ]),
        ]);
    }

    /**
     * The connect form: sends the browser to the member's own server to approve the connection.
     */
    private function connect(PageContext $page): Response
    {
        $handle = ltrim(trim($page->text('handle')), '@');

        if ($page->text('action') === 'options') {
            return $this->options($page);
        }
        if ($page->text('action') !== 'connect') {
            return $this->back($page);
        }
        if (!$this->settings->enabled()) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('Syncing is not currently available. A site administrator needs to enable it before you can connect.'), ENT_QUOTES));

            return $this->back($page);
        }
        if ($handle === '') {
            $this->messages->addError(htmlspecialchars($this->translation->translate('Please enter your AT Protocol handle.'), ENT_QUOTES));

            return $this->back($page);
        }

        if (!self::looksLikeAHandle($handle)) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('That is not a valid AT Protocol handle. A handle looks like yourname.bsky.social.'), ENT_QUOTES));

            return $this->back($page);
        }

        try {
            return $this->renderer->redirect($page, $this->connection->begin($handle));
        } catch (\Exception $e) {
            $this->logger->error('Atmosphere: OAuth start failed: ' . LogText::clean($e->getMessage()));
            $this->messages->addError(Main::sessionMessage($this->translation->translate('Failed to start authentication: %s', ['%s']), ExceptionMessage::forVisitor($e)));

            return $this->back($page);
        }
    }

    /** Whether the text has the shape of a handle: dot-separated names of letters, digits and hyphens, ending in a name that starts with a letter, at most 253 characters. */
    private static function looksLikeAHandle(string $handle): bool
    {
        return strlen($handle) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $handle) === 1;
    }

    /**
     * Whether the member's status updates, videos, audio and photos are also posted to Bluesky. It changes only the signed-in member's own setting.
     */
    private function options(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        $member->standardsitesync_bluesky = $page->text('bluesky') !== '';
        $member->save();
        $this->messages->add(htmlspecialchars($this->translation->translate('Your choice has been saved.'), ENT_QUOTES));

        return $this->back($page);
    }

    /**
     * Where the member's own server sends the browser back, with a `code` and the `state` it was given (or an `error`).
     */
    #[Route('/{lead}account/settings/atmosphere/callback{slash}', name: 'callback', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\OAuthCallback', accountPage: true)]
    public function callback(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }

        $error = $page->text('error');
        if ($error !== '') {
            // What the address says is never shown: it is the member's own server's word, or anybody's who sent the browser here.
            if ($this->connection->abandon($page->text('state'))) {
                $this->messages->addError(htmlspecialchars($this->translation->translate('Your server did not approve the connection.'), ENT_QUOTES));
            } else {
                $this->messages->addError(htmlspecialchars($this->translation->translate('Invalid authentication state. Please try again.'), ENT_QUOTES));
            }

            return $this->back($page);
        }

        $code = $page->text('code');
        if ($code === '') {
            $this->messages->addError(htmlspecialchars($this->translation->translate('No authorization code received.'), ENT_QUOTES));

            return $this->back($page);
        }

        try {
            $result = $this->connection->complete($member, $code, $page->text('state'));
        } catch (\Exception $e) {
            $this->logger->error('Atmosphere: OAuth callback failed: ' . LogText::clean($e->getMessage()));
            $this->messages->addError(Main::sessionMessage($this->translation->translate('Authentication failed: %s', ['%s']), ExceptionMessage::forVisitor($e)));

            return $this->back($page);
        }

        if ($result['outcome'] === Connection::EXPIRED) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('Authentication session expired. Please try again.'), ENT_QUOTES));
        } elseif ($result['outcome'] === Connection::WRONG_STATE) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('Invalid authentication state. Please try again.'), ENT_QUOTES));
        } else {
            $this->messages->add(Main::sessionMessage($this->translation->translate('Successfully connected to your AT Protocol account (%s).', ['%s']), $result['did']));
        }

        return $this->back($page);
    }

    /**
     * Disconnects the member's AT Protocol account, and says how many records could not be taken off it first.
     */
    #[Route('/{lead}account/settings/atmosphere/disconnect{slash}', name: 'disconnect', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\Disconnect', accountPage: true, methods: ['POST'])]
    public function disconnect(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }

        $left = $this->connection->disconnect($member);
        $this->messages->add(htmlspecialchars($this->translation->translate('Disconnected from your AT Protocol account.'), ENT_QUOTES));
        if ($left > 0) {
            $this->messages->addError(htmlspecialchars($this->translation->plural(
                '%d record could not be removed from your account before it was disconnected. It stays there until you remove it from your own account.',
                '%d records could not be removed from your account before it was disconnected. They stay there until you remove them from your own account.',
                $left,
                [$left],
            ), ENT_QUOTES));
        }

        return $this->back($page);
    }

    /**
     * Queues the member's older posts to be written to their account, and says what happened (sent, nothing to send, not connected, or syncing not available).
     */
    #[Route('/{lead}account/settings/atmosphere/backfill{slash}', name: 'backfill', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\Backfill', accountPage: true, methods: ['POST'])]
    public function backfill(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }

        $result = $this->backfill->run($member);
        switch ($result['outcome']) {
            case Backfill::PRIVATE_SITE:
                $this->messages->addError(htmlspecialchars($this->translation->translate('This site is private, so its posts are not synced to a PDS.'), ENT_QUOTES));
                break;
            case Backfill::DISABLED:
                $this->messages->addError(htmlspecialchars($this->translation->translate('Syncing is not currently available. A site administrator needs to enable it before you can connect.'), ENT_QUOTES));
                break;
            case Backfill::NOT_CONNECTED:
                $this->messages->addError(htmlspecialchars($this->translation->translate('Not connected to an AT Protocol account.'), ENT_QUOTES));
                break;
            case Backfill::PUBLICATION_FAILED:
                $this->messages->addError(Main::sessionMessage($this->translation->translate('Failed to create publication record: %s', ['%s']), $result['exception'] === null ? '' : ExceptionMessage::forVisitor($result['exception'])));
                break;
            case Backfill::NOTHING_TO_SEND:
                $this->messages->add(htmlspecialchars($this->translation->translate('No content found to backfill.'), ENT_QUOTES));
                break;
            case Backfill::QUEUED:
                $this->messages->add(htmlspecialchars($this->translation->plural(
                    'Backfill started: %d post queued for sync to your account. It will be processed in the background.',
                    'Backfill started: %d posts queued for sync to your account. They will be processed in the background.',
                    $result['count']
                ), ENT_QUOTES));
                break;
            default:
                $this->messages->add(htmlspecialchars($this->translation->plural(
                    'Backfill complete: %d post processed.',
                    'Backfill complete: %d posts processed.',
                    $result['count']
                ), ENT_QUOTES));
        }

        return $this->back($page);
    }

    /**
     * Redirects to the member's Atmosphere settings page.
     *
     * @param PageContext $page The request being answered
     */
    private function back(PageContext $page): Response
    {
        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'account/settings/atmosphere/');
    }
}
