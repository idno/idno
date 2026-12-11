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
     * What finds the follower records of a local user: the records are stored with the member's record id (`user_id`); one stored before records
     * were named by id holds the member's public id (`user_uuid`) until it is converted, and is found as well. A string is a record id, or a public id when
     * it is an address.
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return list<array<string, string>> The criteria, one for each way a record names the user
     */
    private static function namingUser($user): array
    {
        $criteria = [];
        if ($user instanceof \Idno\Entities\User) {
            $values = $user->referenceValues();
        } else {
            $values = [(string) $user];
            if (str_contains((string) $user, '/')) {
                // A public id (what a plugin written before records were named by id passes) is followed to the record, whose id the followers are stored under
                $record = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findByUuid('entities', (string) $user);
                if (is_array($record) && is_string($record['_id'] ?? null) && $record['_id'] !== '') {
                    array_unshift($values, $record['_id']);
                }
            } elseif ((string) $user !== '') {
                // A record id also names the followers stored by the record's public id
                $record = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', (string) $user);
                if (is_array($record) && is_string($record['uuid'] ?? null) && $record['uuid'] !== '') {
                    $values[] = $record['uuid'];
                }
            }
        }
        foreach ($values as $value) {
            if ($value === '') {
                continue;
            }
            // Accepts the record's public id until stored references are ids.
            $criteria[] = [str_contains($value, '/') ? 'user_uuid' : 'user_id' => $value];
        }

        return $criteria;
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
        foreach (self::namingUser($user) as $naming) {
            $results = static::get([
                'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
                'actor_uri'      => $actorUri,
            ] + $naming, [], 1);

            if (!empty($results) && is_array($results)) {
                return $results[0];
            }
        }

        return false;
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
        $followers = [];
        $skip = $offset;
        // The records that name the user by id come first, then those that still name the user by public id: one list, paged as one
        foreach (self::namingUser($user) as $naming) {
            if (count($followers) >= $limit) {
                break;
            }
            $criteria = ['entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower'] + $naming;
            $results = static::get($criteria, [], $limit - count($followers), $skip);
            if (is_array($results)) {
                array_push($followers, ...$results);
            }
            if (count($followers) < $limit && $skip > 0) {
                $skip = max(0, $skip - (int) static::countFromAll($criteria));
            }
        }

        return $followers;
    }

    /**
     * Count the number of ActivityPub followers for a user.
     *
     * @param \Idno\Entities\User|string $user The local user, or the user's record id
     * @return int
     */
    public static function getFollowerCount($user): int
    {
        $count = 0;
        foreach (self::namingUser($user) as $naming) {
            $count += (int) static::countFromAll([
                'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
            ] + $naming);
        }

        return $count;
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
        $followers = [];
        foreach (self::namingUser($user) as $naming) {
            $found = static::get([
                'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
            ] + $naming, [], PHP_INT_MAX);
            if (is_array($found)) {
                array_push($followers, ...$found);
            }
        }

        if (empty($followers)) {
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
        foreach (self::namingUser($user) as $naming) {
            $kept = 0;
            while ($followers = static::get([
                'entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
            ] + $naming, [], 100, $kept)) {
                foreach ($followers as $follower) {
                    if ($follower->delete()) {
                        $count++;
                    } else {
                        $kept++; // refused by a listener: the next page begins after it, so this cannot loop for ever
                    }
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
