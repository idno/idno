<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Email;
use Idno\Entities\User;
use Idno\Portability\ResultNotifier;
use Psr\Log\LoggerInterface;

/**
 * The mail that ends an import or an export, with the templates it always had.
 */
final class LegacyResultNotifier implements ResultNotifier
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function importFinished(string $userId, bool $succeeded, int $imported = 0, int $skipped = 0, bool $startedBefore = false, bool $stopped = false): void
    {
        $this->send(
            $userId,
            $succeeded ? 'admin/import' : 'admin/import_failure',
            ['imported' => $imported, 'skipped' => $skipped, 'startedBefore' => $startedBefore, 'stopped' => $stopped]
        );
    }

    public function exportFinished(string $userId, bool $succeeded, int $unrendered = 0): void
    {
        $this->send(
            $userId,
            $succeeded ? 'admin/export' : 'admin/export_failure',
            ['unrendered' => $unrendered]
        );
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function send(string $userId, string $template, array $vars = []): void
    {
        try {
            // Accepts the record's public id until stored references are ids (a job queued before members were named by id holds it).
            $user = User::getByUUID($userId, false);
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
