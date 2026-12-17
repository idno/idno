<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\EventQueue;
use Idno\Entities\AsynchronousQueuedEvent;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;

/**
 * Sends a member's existing public posts to their AT Protocol account: each is put in the queue for the worker, or written at once when the
 * site has no worker. A private site writes nothing, whoever asks.
 */
final class Backfill
{
    /** The site is private (`walled_garden`): its posts are written to no PDS */
    public const PRIVATE_SITE = 'private site';

    /** An administrator has not turned syncing on for the site */
    public const DISABLED = 'disabled';

    public const NOT_CONNECTED = 'not connected';

    /** The member's publication record could not be made; the exception is in the result */
    public const PUBLICATION_FAILED = 'publication failed';

    public const NOTHING_TO_SEND = 'nothing to send';

    /** The posts were put in the queue */
    public const QUEUED = 'queued';

    /** The posts were written */
    public const DONE = 'done';

    public function __construct(private readonly Config $config, private readonly EventQueue $queue, private readonly SyncSettings $settings)
    {
    }

    /**
     * @return array{outcome: string, count: int, exception: \Exception|null}
     */
    public function run(User $user): array
    {
        // Nothing posted on a private site is written to a PDS
        if (!$this->config->isPublicSite()) {
            return $this->result(self::PRIVATE_SITE);
        }

        if (!$this->settings->enabled()) {
            return $this->result(self::DISABLED);
        }

        $session = Main::getATProtoSessionForUser($user);
        if (empty($session['access_token']) || empty($session['did'])) {
            return $this->result(self::NOT_CONNECTED);
        }

        // Ensure the publication record exists
        $client = null;
        try {
            $client = new ATProtoClient($session);
            $client->putPublication();
            Main::saveAfterSuccess($user, $client);
        } catch (\Exception $e) {
            Main::logFailure('Failed to create publication for backfill', $e, $user, $client);

            return $this->result(self::PUBLICATION_FAILED, 0, $e);
        }

        // This member's published posts
        $entities = Entity::get(
            [
                'publish_status' => 'published',
                'owner'          => $user->getID(),
            ],
            [],
            PHP_INT_MAX,
            0
        );

        if (empty($entities)) {
            return $this->result(self::NOTHING_TO_SEND);
        }

        $useAsync = $this->queue->isAsynchronous();
        $count = 0;

        foreach ($entities as $entity) {
            // Skip non-content entities
            if ($entity instanceof User || $entity instanceof AsynchronousQueuedEvent) {
                continue;
            }

            $type = $entity->getActivityStreamsObjectType();
            if (empty($type) || $type === 'entity') {
                continue;
            }

            // Only sync public content
            if (method_exists($entity, 'isPublic') && !$entity->isPublic()) {
                continue;
            }

            if ($useAsync) {
                $this->queue->enqueue('default', 'atmosphere/backfill', [
                    'entity_id' => $entity->getID(),
                ], $user->getID());
            } else {
                // Synchronous fallback: sync directly
                $client = null;
                try {
                    $client = new ATProtoClient(Main::getATProtoSessionForUser($user));

                    if (!$client->documentExists($entity)) {
                        $client->putDocument($entity);
                        Main::saveAfterSuccess($user, $client);
                    }
                } catch (\Exception $e) {
                    Main::logFailure('Backfill error for entity ' . $entity->getID(), $e, $user, $client);
                }
            }

            $count++;
        }

        return $this->result($useAsync ? self::QUEUED : self::DONE, $count);
    }

    /**
     * @return array{outcome: string, count: int, exception: \Exception|null}
     */
    private function result(string $outcome, int $count = 0, ?\Exception $exception = null): array
    {
        return ['outcome' => $outcome, 'count' => $count, 'exception' => $exception];
    }
}
