<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Core\Email;
use Idno\Core\EventQueue;
use Idno\Http\Page\SiteAddresses;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The mails this plugin sends. Each is put together here from a case, so that what goes to whom is decided in one place:
 *
 * - a reporter is told that the report arrived and, later, whether something was done. Never what was done, and never which administrator did it;
 * - the member a case is about is told what happened to their content or account and the reason. Never who reported them, and never which
 *   administrator acted;
 * - administrators are told about a new report, with the reporter's own words.
 *
 * The mail is written by one template (`templates/email/moderation/mail` and its text twin), in the site's language, with the parts every mail of the
 * site is written with: every value in it is escaped, and links are built on the site's configured address. It is put together when something happens
 * and sent from the queue, so a slow mail server does not hold up the page.
 */
#[Autoconfigure(public: true)]
final class Notices
{
    /** The event the queue runs to send a mail that `deliver()` put together */
    public const EVENT = 'moderation/mail';

    /**
     * Builds the service from the settings, the queue and the site's addresses.
     *
     * @param Settings $settings the moderation settings, which give the contact address printed in the mail
     * @param EventQueue $queue the queue the mail is sent from
     * @param SiteAddresses $addresses the site's addresses, which links in the mail are built on
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly EventQueue $queue,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Puts a mail together.
     *
     * @param string               $kind 'received', 'reviewed', 'content-removed', 'banned', 'restored', 'ban-lifted' or 'new-report'
     * @param array<string, mixed> $vars 'case' (ModerationCase) and, by kind: 'action_taken', 'category' (a reason's label), 'reason' (its label), 'urgent', 'description'
     * @return array{subject: string, html: string, text: string} the subject, and the mail as HTML and as plain text
     */
    public function compose(string $kind, array $vars = []): array
    {
        $case = ($vars['case'] ?? null) instanceof ModerationCase ? $vars['case'] : null;
        $snapshot = $case !== null && is_array($case->snapshot) ? $case->snapshot : [];
        $name = $case !== null ? (string) (($snapshot['author_name'] ?? '') !== '' ? $snapshot['author_name'] : $case->subject_name) : '';
        $excerpt = trim((string) ($snapshot['title'] ?? '') . "\n" . (string) ($snapshot['text'] ?? ''));
        if (mb_strlen($excerpt) > 280) {
            $excerpt = mb_substr($excerpt, 0, 280) . '…';
        }
        $target = $case !== null ? (string) ($snapshot['url'] ?? '') : '';

        return Email::drawMail('moderation/mail', [
            'kind' => $kind,
            'type' => $case !== null ? (string) $case->target_type : 'post',
            'who' => $name,
            'excerpt' => $excerpt,
            'contact' => $this->settings->contactEmail(),
            'category' => (string) ($vars['category'] ?? ''),
            'reason' => (string) ($vars['reason'] ?? ''),
            'urgent' => !empty($vars['urgent']),
            'description' => (string) ($vars['description'] ?? ''),
            'action_taken' => !empty($vars['action_taken']),
            'link' => $target !== '' ? $this->onSite($target) : '',
            'case_path' => $case !== null ? 'admin/moderation/case/' . $case->getID() : '',
        ]);
    }

    /**
     * Puts a mail together and sends it through the queue. An address that is not an address gets nothing.
     *
     * @param array<string, mixed> $vars see compose()
     */
    public function deliver(string $kind, string $to, array $vars = []): void
    {
        $to = trim($to);
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $mail = $this->compose($kind, $vars);
        if ($mail['subject'] === '') {
            return;
        }
        $this->queue->enqueue('default', self::EVENT, ['to' => $to, 'subject' => $mail['subject'], 'html' => $mail['html'], 'text' => $mail['text']]);
    }

    /**
     * Sends a mail that deliver() queued.
     *
     * @param array<string, mixed> $mail 'to', 'subject', 'html', 'text'
     */
    public function send(array $mail): void
    {
        if (empty($mail['to']) || empty($mail['subject'])) {
            return;
        }
        $email = new Email();
        $email->setSubject((string) $mail['subject']);
        $email->addTo((string) $mail['to']);
        $email->setHTMLBody((string) ($mail['html'] ?? ''), false);
        if (!empty($mail['text'])) {
            $email->setTextBody((string) $mail['text'], false);
        }
        $email->send();
    }

    /**
     * An address of this site as the site's configured address writes it: a case keeps the address as the request that reported it built it, and a mail
     * is read later, by someone else, who must be sent to the address the site says it has.
     */
    public function onSite(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['path']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return '';
        }
        $base = rtrim($this->addresses->configuredUrl(), '/');
        $basePath = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
        $path = $parts['path'];
        if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
            $path = substr($path, strlen($basePath));
        }

        return $base . $path . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }
}
