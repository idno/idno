<?php

namespace IdnoPlugins\ActivityPub\Entities;

/**
 * Represents an ActivityPub follower relationship.
 * Stored as a standard Idno entity, discriminated by entity_subtype.
 */
#[\Idno\Storage\Attribute\AsEntity('activitypub_follower')]
#[\Idno\Storage\Attribute\IndexedField('actor_uri')]
#[\Idno\Storage\Attribute\IndexedField('user_id')]
class ActivityPubFollower extends \Idno\Common\Entity
{

    function getTitle()
    {
        return $this->actor_name ?: $this->actor_handle ?: $this->actor_uri;
    }

    function getDescription()
    {
        return 'ActivityPub follower: ' . $this->actor_uri;
    }

    function getActivityStreamsObjectType()
    {
        return false; // Not a publishable content type
    }

    /**
     * What finds the follower records of a local user: the records name the member by record id (`user_id`).
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return array<string, string>
     */
    private static function namingUser($user): array
    {
        return ['user_id' => $user instanceof \Idno\Entities\User ? (string) $user->getID() : (string) $user];
    }

    /**
     * Find a follower record by remote actor URI and local user.
     *
     * @param string $actorUri Remote actor's ActivityPub ID
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return ActivityPubFollower|false
     */
    public static function getByActorAndUser(string $actorUri, $user)
    {
        $results = static::get([
            'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
            'actor_uri'      => $actorUri,
        ] + self::namingUser($user), [], 1);

        return !empty($results) && is_array($results) ? $results[0] : false;
    }

    /**
     * Get all followers for a local user, paginated.
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @param int    $limit    Max results
     * @param int    $offset   Offset for pagination
     * @return array Array of ActivityPubFollower entities
     */
    public static function getFollowersForUser($user, int $limit = 40, int $offset = 0): array
    {
        $results = static::get(['entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower'] + self::namingUser($user), [], $limit, $offset);

        return is_array($results) ? $results : [];
    }

    /**
     * Count the number of ActivityPub followers for a user.
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return int
     */
    public static function getFollowerCount($user): int
    {
        return (int) static::countFromAll([
            'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
        ] + self::namingUser($user));
    }

    /**
     * Get deduplicated inbox URLs for all of a user's followers.
     * Prefers shared inboxes for efficiency (one delivery per server).
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return array Array of unique inbox URLs
     */
    public static function getUniqueInboxesForUser($user): array
    {
        $followers = static::get([
            'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
        ] + self::namingUser($user), [], PHP_INT_MAX);

        if (empty($followers) || !is_array($followers)) {
            return [];
        }

        $inboxes = [];
        $sharedInboxServers = []; // Track which servers we've added a shared inbox for

        foreach ($followers as $follower) {
            $sharedInbox = $follower->actor_shared_inbox;
            $personalInbox = $follower->actor_inbox;

            if (!empty($sharedInbox)) {
                // Use shared inbox - deduplicate by inbox URL
                $parsed = parse_url($sharedInbox);
                $serverKey = ($parsed['host'] ?? '') . ':' . ($parsed['port'] ?? '');
                if (!isset($sharedInboxServers[$serverKey])) {
                    $sharedInboxServers[$serverKey] = true;
                    $inboxes[] = $sharedInbox;
                }
            } elseif (!empty($personalInbox)) {
                // Fall back to personal inbox
                $inboxes[] = $personalInbox;
            }
        }

        return array_unique($inboxes);
    }

    /**
     * Remove every follower record of a local user (the user is gone).
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return int Number of records deleted
     */
    public static function removeForUser($user): int
    {
        $count = 0;
        $kept = 0;
        while ($followers = static::get([
            'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
        ] + self::namingUser($user), [], 100, $kept)) {
            foreach ($followers as $follower) {
                if ($follower->delete()) {
                    $count++;
                } else {
                    $kept++; // refused by a listener: the next page begins after it, so this cannot loop for ever
                }
            }
        }

        return $count;
    }

    /**
     * Remove all follower records for a given remote actor.
     *
     * @param string $actorUri Remote actor's ActivityPub ID
     * @return int Number of records deleted
     */
    public static function removeByActor(string $actorUri): int
    {
        $followers = static::get([
            'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
            'actor_uri'      => $actorUri,
        ], [], PHP_INT_MAX);

        $count = 0;
        if (is_array($followers)) {
            foreach ($followers as $follower) {
                if ($follower->delete()) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
