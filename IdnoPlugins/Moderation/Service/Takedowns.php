<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Common\Entity;
use Idno\Core\EventDispatcher;
use Idno\Entities\User;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Taking posts down and putting them back, through the core methods (`Entity::moderate()`, `unmoderate()`) and the events other plugins listen to
 * (`moderation/takedown`, `moderation/restore`: ActivityPub tells the followers' servers).
 */
#[Autoconfigure(public: true)]
final class Takedowns
{
    /**
     * Takes the event dispatcher, the moderation records and the test of what counts as a post.
     */
    public function __construct(
        private readonly EventDispatcher $events,
        private readonly Records $records,
        private readonly Targets $targets,
    )
    {
    }

    /** Takes a post down: it is hidden from everyone but its author and administrators. */
    public function takedown(Entity $entity): bool
    {
        if ($entity->isModerated()) {
            return true;
        }
        // (asked before the post is marked: a post that is taken down no longer announces anything)
        $announced = $entity->announcesMentions();
        $entity->moderate(Entity::MODERATION_REMOVED);
        if (!$entity->save(true)) {
            return false;
        }
        $this->events->triggerEvent('moderation/takedown', ['object' => $entity]);
        if ($announced) {
            $this->events->triggerEvent('moderation/announce-removal', ['object' => $entity]);
        }

        return true;
    }

    /** Puts a post that was taken down back as it was. */
    public function restore(Entity $entity): bool
    {
        if (!$entity->isModerated()) {
            return true;
        }
        $entity->unmoderate();
        // The post of a member who is banned with everything hidden goes back to being hidden with the rest; lifting the ban brings it back
        $owner = $entity->getOwner();
        if ($owner instanceof User && $owner->isHiddenByBan() && $entity->getPublishStatus() === 'published') {
            $entity->moderate(Entity::MODERATION_HIDDEN);

            return (bool) $entity->save(true);
        }
        if (!$entity->save(true)) {
            return false;
        }
        if ($entity->getPublishStatus() === 'published') {
            $this->events->triggerEvent('moderation/restore', ['object' => $entity]);
        }

        return true;
    }

    /**
     * Hides every published post of a member. Posts that are drafts, or that were taken down one by one, are left as they are.
     *
     * @return int How many posts were hidden
     */
    public function hideAllBy(User $member): int
    {
        return $this->eachPostBy($member, function (Entity $entity): bool {
            $status = $entity->getPublishStatus();
            if ($entity->isModerated() || (!empty($status) && $status !== 'published')) {
                return false;
            }
            $entity->moderate(Entity::MODERATION_HIDDEN);

            return (bool) $entity->save(true);
        });
    }

    /**
     * Puts back the posts that hideAllBy() hid, and only those.
     *
     * @return int How many posts were put back
     */
    public function unhideAllBy(User $member): int
    {
        return $this->eachPostBy($member, function (Entity $entity): bool {
            if ($entity->getModerationStatus() !== Entity::MODERATION_HIDDEN) {
                return false;
            }
            $entity->unmoderate();

            return (bool) $entity->save(true);
        });
    }

    /**
     * Applies `$change` to each post of the member, a hundred at a time, and returns how many it changed (the calls that returned true).
     */
    private function eachPostBy(User $member, callable $change): int
    {
        $id = (string) $member->getID();
        $changed = 0;
        $offset = 0;
        do {
            $batch = $this->records->unrestricted(static fn (): array => Entity::getFromAll(['owner' => $id], [], 100, $offset) ?: []);
            foreach ($batch as $entity) {
                if ($this->targets->isPost($entity) && $change($entity)) {
                    $changed++;
                }
            }
            $offset += 100;
        } while (count($batch) === 100);

        return $changed;
    }
}
