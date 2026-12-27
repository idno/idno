<?php

namespace IdnoPlugins\ActivityPub\Entities;

/**
 * One account on another server that follows one of this site's members.
 *
 * The stored fields that matter are `user_id` (the record id of the member being followed),
 * `actor_uri` (the follower's actor address, which identifies them), `actor_name` and `actor_handle`
 * (how to show them), and `actor_inbox` and `actor_shared_inbox` (where to deliver to them; the
 * shared inbox is preferred, so a server with many followers is sent a post once).
 *
 * It is a record the site keeps for itself, never shown as a post.
 */
#[\Idno\Storage\Attribute\AsEntity('activitypub_follower')]
#[\Idno\Storage\Attribute\IndexedField('actor_uri')]
#[\Idno\Storage\Attribute\IndexedField('user_id')]
class ActivityPubFollower extends \Idno\Common\Entity
{

    /**
     * The follower's display name, falling back to their handle and then their actor address.
     *
     * @return string The name, handle or actor address of the follower
     */
    function getTitle()
    {
        return $this->actor_name ?: $this->actor_handle ?: $this->actor_uri;
    }

    /**
     * A line that says whose follower record this is.
     *
     * @return string A line naming the follower's actor address
     */
    function getDescription()
    {
        return 'ActivityPub follower: ' . $this->actor_uri;
    }

    /**
     * A follower is not a post, so it has no activity stream type and is never published.
     *
     * @return false Always false
     */
    function getActivityStreamsObjectType()
    {
        return false; // Not a publishable content type
    }

    /**
     * What finds the follower records of a local user: the records name the member by record id (`user_id`).
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return array<string, string> The search term that matches a follower's `user_id` to the member's record id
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
     * @return ActivityPubFollower|false The record, or false when that actor does not follow that user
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
     * @return int The number of followers the member has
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
