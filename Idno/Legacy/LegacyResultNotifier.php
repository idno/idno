<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Email;
use Idno\Entities\User;
use Idno\Portability\ResultNotifier;
use Psr\Log\LoggerInterface;

/**
 * Emails the member who started an import or an export to say how it ended, and logs a warning when that mail cannot be made or sent. The mail's
 * text and subject come from the `admin/import`, `admin/export` and failure templates.
 */
final class LegacyResultNotifier implements ResultNotifier
{
    /**
     * Builds the notifier with the logger that gets the warning when a mail cannot be made or sent.
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * Tells the member the import has ended, with how many posts were imported and skipped, and whether it was started before or stopped.
     */
    public function importFinished(string $userId, bool $succeeded, int $imported = 0, int $skipped = 0, bool $startedBefore = false, bool $stopped = false): void
    {
        $this->send(
            $userId,
            $succeeded ? 'admin/import' : 'admin/import_failure',
            ['imported' => $imported, 'skipped' => $skipped, 'startedBefore' => $startedBefore, 'stopped' => $stopped]
        );
    }

    /**
     * Tells the member the export has ended, with how many items could not be drawn and how many files could not be read.
     */
    public function exportFinished(string $userId, bool $succeeded, int $unrendered = 0, int $filesUnread = 0): void
    {
        $this->send(
            $userId,
            $succeeded ? 'admin/export' : 'admin/export_failure',
            ['unrendered' => $unrendered, 'files_unread' => $filesUnread]
        );
    }

    /**
     * @param array<string, mixed> $vars
     */
    /**
     * Sends the template to the member as email. Never throws: a member with no address, or a mail that fails, is logged as a warning.
     */
    private function send(string $userId, string $template, array $vars = []): void
    {
        try {
            $user = User::getByID($userId);
            if (!$user instanceof User || empty($user->email)) {
                $this->logger->warning('There is nobody to tell how the import or export ended.');

                return;
            }
            $mail = new Email();
            // The template writes the subject
            $mail->setBodyFromTemplate($template, $vars);
            $mail->addTo($user->email);
            if ($mail->send() === 0) {
                $this->logger->warning('The mail that ends an import or export was not sent (' . (string) $mail->lastFailure() . ').');
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The mail that ends an import or export could not be made: ' . $e::class);
        }
    }
}
