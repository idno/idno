<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Common\Entity;
use Idno\Entities\User;

/**
 * Builds ActivityPub activity objects for outbound federation.
 * Uses plain arrays rather than the ActivityPhp library for full control over outgoing activities.
 */
class ActivityBuilder
{

    const CONTEXT = [
        'https://www.w3.org/ns/activitystreams',
        'https://w3id.org/security/v1',
    ];

    /**
     * Extended context including GoToSocial namespace for interaction policies
     * and FEP-044f terms for quote post support.
     */
    const CONTEXT_WITH_QUOTES = [
        'https://www.w3.org/ns/activitystreams',
        'https://w3id.org/security/v1',
        [
            'gts'                  => 'https://gotosocial.org/ns#',
            'interactionPolicy'    => ['@id' => 'gts:interactionPolicy', '@type' => '@id'],
            'canQuote'             => ['@id' => 'gts:canQuote', '@type' => '@id'],
            'automaticApproval'    => ['@id' => 'gts:automaticApproval', '@type' => '@id'],
            'QuoteAuthorization'   => 'https://w3id.org/fep/044f#QuoteAuthorization',
            'QuoteRequest'         => 'https://w3id.org/fep/044f#QuoteRequest',
            'interactingObject'    => ['@id' => 'gts:interactingObject', '@type' => '@id'],
            'interactionTarget'    => ['@id' => 'gts:interactionTarget', '@type' => '@id'],
        ],
    ];

    const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';

    /**
     * The keys of an object that no content type may change: who a post is by, who it is addressed to, when it was
     * published and who may quote it. They are set again from the generic object after asActivityPubObject().
     */
    const FIXED_KEYS = ['id', 'attributedTo', 'to', 'cc', 'published', 'interactionPolicy'];

    /**
     * Entity subtypes that are not publishable content and should be excluded
     * from outbox counts and content queries.
     * Uses '!' prefix for DB-level exclusion via Entity::countFromX/getFromX.
     */
    const NON_CONTENT_SUBTYPES = [
        '!Idno\\Entities\\User',
        '!IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower',
        '!Idno\\Entities\\AsynchronousQueuedEvent',
    ];

    /**
     * Is this entity a post that other servers may have: public, published, of a real content
     * type, and by a member? Only such a post is served as an ActivityPub object when another
     * server fetches it.
     *
     * A post whose content type throws when asked for its object is not federated (it is logged, with the class of the failure only).
     *
     * A post with no publish status counts as published (posts from before there were drafts
     * have none). On a private site (`walled_garden`) no post is federated.
     *
     * @param mixed $entity The record to test; anything that is not a post is not federated
     *
     * @return bool True when federation is on and the post is public, published, by a member in good standing, and of a type that is announced; false otherwise
     */
    public static function isFederated($entity): bool
    {
        if (!Main::federates()) {
            return false;
        }
        if (!self::isPost($entity)) {
            return false;
        }
        if (!$entity->isPublic()) {
            return false;
        }
        $status = $entity->getPublishStatus();
        if (!empty($status) && $status !== 'published') {
            return false;
        }

        // A banned member's posts, and those of an account that is being deleted, are not served: their actor is gone
        $owner = $entity->getOwner();
        if (!($owner instanceof User) || $owner->isBanned() || $owner->isClosed()) {
            return false;
        }

        // A content type that is not something to announce (a static page) says so by giving no object. One that fails to give an object is
        // not announced either, and the failure stays with that post: it must not break the save, the outbox or the post's own page.
        try {
            return self::buildObject($entity) !== null;
        } catch (\Throwable $e) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: the content type ' . $entity::class . ' failed to give its object (' . $e::class . '); the post is not federated');

            return false;
        }
    }

    /**
     * Is this a record of a content type, as opposed to a member, a follower, a queued event or a record of
     * another kind (a link preview, a token)? Whether the post is public or published is another question
     * (isFederated()), and whether its type is announced at all is the type's (Entity::asActivityPubObject()).
     *
     * @param mixed $entity The value to test; anything that is not an Entity is not a post
     *
     * @return bool True when the record is of a content type; false for a member, a follower, a queued event or any other kind of record
     */
    public static function isPost($entity): bool
    {
        if (!($entity instanceof Entity) || $entity instanceof User) {
            return false;
        }
        if ($entity instanceof \IdnoPlugins\ActivityPub\Entities\ActivityPubFollower
            || $entity instanceof \Idno\Entities\AsynchronousQueuedEvent
        ) {
            return false;
        }
        $type = $entity->getActivityStreamsObjectType();

        return !empty($type) && $type !== 'entity';
    }

    /**
     * A post as a document of its own: what a server gets when it fetches the post by its id
     * or its address. It is buildObject() and the context that deliveries carry, and nothing
     * else, so that a server that fetches a post reads exactly what a server that was sent it
     * read.
     *
     * @param Entity $entity The post to describe
     *
     * @return array|null null when the post's type is not announced to other servers
     */
    public static function buildDocument(Entity $entity): ?array
    {
        $object = self::buildObject($entity);

        return $object === null ? null : ['@context' => self::CONTEXT_WITH_QUOTES] + $object;
    }

    /**
     * Convert an Idno entity to an ActivityPub object (Note, Article, etc.).
     *
     * This is the only place a post is turned into an ActivityPub object. Deliveries, the
     * outbox and the post's own address all use it. The object every post gets is
     * genericObject(); the post's content type may change it (Entity::asActivityPubObject()),
     * or give none. What it returns is then finished: who the post is by and to whom it is
     * addressed are the generic object's whatever the type says, and the content is
     * sanitised, so that markup a member stored never goes out as it is.
     *
     * @param Entity $entity The Idno entity
     * @return array|null ActivityPub object, or null when the post's type is not announced to other servers
     */
    public static function buildObject(Entity $entity): ?array
    {
        $generic = self::genericObject($entity);
        $object = $entity->asActivityPubObject($generic);
        if ($object === null) {
            return null;
        }

        foreach (self::FIXED_KEYS as $key) {
            if (array_key_exists($key, $generic)) {
                $object[$key] = $generic[$key];
            }
        }
        if (isset($object['content']) && is_string($object['content'])) {
            $object['content'] = \Idno\Core\Idno::site()->template()->sanitize_html($object['content']);
        }

        return $object;
    }

    /**
     * The object every post is, before its content type has a say: a Note, or an Article when the type is an article, with the post's content, tags, the images in
     * its body, what it replies to and where it is.
     *
     * @param Entity $entity The post to describe
     *
     * @return array The object: id, type, url, attributedTo, published, addressing, content and the rest of the post's fields
     */
    private static function genericObject(Entity $entity): array
    {
        $apType = $entity->getActivityStreamsObjectType() === 'article' ? 'Article' : 'Note';
        $owner = $entity->getOwner();

        $object = [
            'id'           => $entity->publicId(),
            'type'         => $apType,
            'url'          => $entity->getURL(),
            'attributedTo' => $entity->getActivityPubActorID(),
            'published'    => date(\DateTime::RFC3339, $entity->created),
            'to'           => $entity->getAddressedTo(),
            'cc'           => [],
        ];

        // Add followers collection to cc for public content
        if ($owner && $entity->isPublic()) {
            $object['cc'][] = $owner->getActivityPubFollowersURL();
        }

        if ($apType === 'Article') {
            $object['name'] = $entity->getPublicTitle();
        }
        $object['content'] = $entity->getFormattedContent();

        // Updated time: only for a post changed after it was published
        if ($entity->updated && $entity->updated > $entity->created) {
            $object['updated'] = date(\DateTime::RFC3339, $entity->updated);
        }

        // Tags/hashtags
        $tags = $entity->getHashTagObjects();
        if (!empty($tags)) {
            $object['tag'] = $tags;
        }

        // Attachments (the images in the body)
        $attachments = $entity->getFormattedAttachments();
        if (!empty($attachments)) {
            $object['attachment'] = $attachments;
        }

        // Reply handling
        if ($entity->isReply()) {
            $replyUrls = $entity->getReplyToURLs();
            if (!empty($replyUrls)) {
                $object['inReplyTo'] = is_array($replyUrls) ? $replyUrls[0] : $replyUrls;
            }
        }

        // Interaction policy: allow anyone to quote (FEP-044f)
        $object['interactionPolicy'] = [
            'canQuote' => [
                'automaticApproval' => [self::PUBLIC_AUDIENCE],
            ],
        ];

        // Location data (for checkins). Other servers are never signed in, so they get what a
        // visitor may be told (Entity::publicLocation()), whoever is signed in while this is
        // built; and an inexact position is of no use to them, so then they get none at all.
        $location = $entity->publicLocation();
        if ($location['precise'] && is_numeric($location['latitude'] ?? null) && is_numeric($location['longitude'] ?? null)) {
            $place = [
                'type' => 'Place',
            ];
            if (!empty($location['placename'])) {
                $place['name'] = $location['placename'];
            } elseif (!empty($location['address'])) {
                $place['name'] = $location['address'];
            }
            $place['latitude'] = (float) $location['latitude'];
            $place['longitude'] = (float) $location['longitude'];
            $object['location'] = $place;
        }

        return $object;
    }

    /**
     * A member as an ActivityPub actor. This is the only place a member is turned into one:
     * the actor's own address and the member's profile, asked for as ActivityPub, both use it.
     *
     * @param User $user The member to describe
     *
     * @return array The Person document for the member
     */
    public static function buildActor(User $user): array
    {
        $actorId = $user->getActivityPubActorID();

        $person = [
            '@context' => [
                'https://www.w3.org/ns/activitystreams',
                'https://w3id.org/security/v1',
                [
                    'toot'                 => 'http://joinmastodon.org/ns#',
                    'discoverable'         => 'toot:discoverable',
                    'gts'                  => 'https://gotosocial.org/ns#',
                    'interactionPolicy'    => ['@id' => 'gts:interactionPolicy', '@type' => '@id'],
                    'canQuote'             => ['@id' => 'gts:canQuote', '@type' => '@id'],
                    'automaticApproval'    => ['@id' => 'gts:automaticApproval', '@type' => '@id'],
                ],
            ],
            'id'                        => $actorId,
            'type'                      => 'Person',
            'url'                       => $user->getURL(),
            'preferredUsername'         => $user->getHandle(),
            'name'                      => $user->getName(),
            'summary'                   => $user->getDescription(),
            'manuallyApprovesFollowers' => false,
            'discoverable'              => true,
            'inbox'                     => $actorId . '/inbox',
            'outbox'                    => $actorId . '/outbox',
            'followers'                 => $actorId . '/followers',
            'following'                 => $actorId . '/following',
            'publicKey'                 => $user->getPublicKey(),
            'endpoints'                 => $user->getActivityPubEndpoints(),
            'followersCount'            => \IdnoPlugins\ActivityPub\Entities\ActivityPubFollower::getFollowerCount($user),
            'followingCount'            => 0,
            'statusesCount'             => (int) Entity::countFromX(
                self::NON_CONTENT_SUBTYPES, [
                'owner'          => $user->getID(),
                'publish_status' => 'published',
                'access'         => 'PUBLIC',
                ]
            ),
        ];

        $icon = $user->getIcon();
        if ($icon) {
            $mime = Entity::getMediaMimeType($icon);
            $person['icon'] = [
                'type'      => 'Image',
                'url'       => $icon,
                'mediaType' => $mime ?: 'image/png',
            ];
        }

        return $person;
    }

    /**
     * Build a Create activity wrapping an entity.
     *
     * The activity is published when its post was: its `published` is the object's `published`, the
     * post's creation time, so a Create built again (for the outbox, or sent again) is the same.
     *
     * @param Entity $entity The entity being created
     * @return array|null ActivityPub Create activity, or null when the post's type is not announced to other servers
     */
    public static function buildCreate(Entity $entity): ?array
    {
        $object = self::buildObject($entity);
        if ($object === null) {
            return null;
        }
        $owner = $entity->getOwner();

        return self::wrapActivity('Create', $owner, $object, $entity->publicId() . '#create', $object['published']);
    }

    /**
     * Build an Update activity wrapping an entity.
     *
     * The activity is published when the post was last changed, the object's `updated`; a post that
     * was never changed since it was published has no `updated`, and the activity carries the time
     * the post was published.
     *
     * @param Entity $entity The entity being updated
     * @return array|null ActivityPub Update activity, or null when the post's type is not announced to other servers
     */
    public static function buildUpdate(Entity $entity): ?array
    {
        $object = self::buildObject($entity);
        if ($object === null) {
            return null;
        }
        $owner = $entity->getOwner();

        return self::wrapActivity('Update', $owner, $object, $entity->publicId() . '#update-' . time(), $object['updated'] ?? $object['published']);
    }

    /**
     * Build a Delete activity for an entity.
     *
     * @param Entity $entity The entity being deleted
     * @return array|null ActivityPub Delete activity with Tombstone object, or null when the post's type is not announced to other servers (it was never sent)
     */
    public static function buildDelete(Entity $entity): ?array
    {
        // The type the post was sent as: its object's, whatever state the post is in now
        try {
            $object = self::buildObject($entity);
        } catch (\Throwable) {
            // A post whose type cannot be rendered is still taken back from the servers that have it
            $object = ['type' => $entity->getActivityStreamsObjectType() === 'article' ? 'Article' : 'Note'];
        }
        if ($object === null) {
            return null;
        }
        $apType = $object['type'] ?? 'Note';
        $owner = $entity->getOwner();

        $tombstone = [
            'id'         => $entity->publicId(),
            'type'       => 'Tombstone',
            'formerType' => $apType,
        ];

        $activity = self::wrapActivity('Delete', $owner, $tombstone, $entity->publicId() . '#delete');

        // Deletions should be addressed to public + followers
        if ($owner) {
            $activity['to'] = [self::PUBLIC_AUDIENCE];
            $activity['cc'] = [$owner->getActivityPubFollowersURL()];
        }

        return $activity;
    }

    /**
     * The activity that tells other servers a local account is gone: a Delete whose object is the actor itself, which Mastodon and the other servers
     * answer by removing what they hold of the actor (its posts included), so no Delete is sent for each post.
     *
     * @param User $actor The account that is being deleted
     * @return array ActivityPub Delete activity
     */
    public static function buildActorDelete(User $actor): array
    {
        $actorId = $actor->getActivityPubActorID();

        return [
            '@context'  => 'https://www.w3.org/ns/activitystreams',
            'id'        => $actorId . '#delete-' . time() . '-' . bin2hex(random_bytes(4)),
            'type'      => 'Delete',
            'actor'     => $actorId,
            'to'        => [self::PUBLIC_AUDIENCE],
            'object'    => $actorId,
        ];
    }

    /**
     * Build an Accept activity in response to a Follow.
     *
     * @param array $followActivity The original Follow activity being accepted
     * @param User  $user           The local user accepting the follow
     * @return array ActivityPub Accept activity
     */
    public static function buildAccept(array $followActivity, User $user): array
    {
        $actorId = $user->getActivityPubActorID();

        // Build a minimal embedded Follow object containing only the standard
        // ActivityPub properties.  The original Follow from the remote server
        // may include implementation-specific fields whose short names are
        // defined in contexts we don't carry.  Echoing those fields back
        // without their original context causes strict JSON-LD processors
        // (e.g. Fedify, used by Ghost) to fail deserialization.  Keeping
        // only id/type/actor/object ensures every term resolves under the
        // Accept's own ActivityStreams context.
        $followObject = [
            'id'     => $followActivity['id'] ?? '',
            'type'   => $followActivity['type'] ?? 'Follow',
            'actor'  => is_string($followActivity['actor'] ?? null)
                            ? $followActivity['actor']
                            : ($followActivity['actor']['id'] ?? ''),
            'object' => is_string($followActivity['object'] ?? null)
                            ? $followActivity['object']
                            : ($followActivity['object']['id'] ?? ''),
        ];

        $followerActor = $followObject['actor'];

        $accept = [
            // Use only the ActivityStreams context — the security/v1 context
            // is not needed for Accept activities and adding unnecessary
            // contexts can cause issues with strict JSON-LD processors.
            '@context'  => 'https://www.w3.org/ns/activitystreams',
            'id'        => $actorId . '#accept-' . md5($followActivity['id'] ?? time()),
            'type'      => 'Accept',
            'actor'     => $actorId,
            'object'    => $followObject,
        ];

        // Address the Accept to the remote actor who sent the Follow.
        // Use an array for the `to` field per ActivityStreams convention —
        // while JSON-LD normalizes strings and arrays equivalently, some
        // implementations pre-process addressing fields expecting arrays.
        if (!empty($followerActor)) {
            $accept['to'] = [$followerActor];
        }

        return $accept;
    }

    /**
     * Build an Accept activity in response to a QuoteRequest (FEP-044f).
     *
     * @param array  $quoteRequest The original QuoteRequest activity
     * @param User   $user         The local user whose post is being quoted
     * @param string $stampUrl     The QuoteAuthorization stamp URL
     * @return array ActivityPub Accept activity
     */
    public static function buildQuoteAccept(array $quoteRequest, User $user, string $stampUrl): array
    {
        $actorId = $user->getActivityPubActorID();
        $requestActor = self::idOf($quoteRequest['actor'] ?? '');

        // Only the request's own standard properties are sent back, each as an id. The
        // request may hold the whole quoting post, with terms from contexts this Accept
        // does not carry, and the Accept is matched to the request by its id.
        $request = [
            'id'         => $quoteRequest['id'] ?? '',
            'type'       => 'QuoteRequest',
            'actor'      => $requestActor,
            'object'     => self::idOf($quoteRequest['object'] ?? ''),
            'instrument' => self::idOf($quoteRequest['instrument'] ?? ''),
        ];

        return [
            '@context'  => self::CONTEXT_WITH_QUOTES,
            'id'        => $actorId . '#quote-accept-' . md5($quoteRequest['id'] ?? time()),
            'type'      => 'Accept',
            'actor'     => $actorId,
            'to'        => $requestActor,
            'object'    => $request,
            'result'    => $stampUrl,
            'published' => date(\DateTime::RFC3339),
        ];
    }

    /**
     * The id of something that is given as an id or as an object with one
     *
     * @param mixed $value A string (taken as the id) or an array with a string `id`; anything else has no id
     * @return string The id, or an empty string when there is none
     */
    public static function idOf($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value) && isset($value['id']) && is_string($value['id'])) {
            return $value['id'];
        }

        return '';
    }

    /**
     * The address of the QuoteAuthorization stamp for a quote approval (FEP-044f).
     *
     * A stamp is not stored: its address holds the quoted post and the quoting post, and an
     * HMAC of both made with the site's secret, so it cannot be made up by anyone else.
     *
     * The two addresses are in the path as unpadded base64url, so the stamp's address has
     * no character that a URL library would write another way. A server that verifies a
     * quote compares the address it requested, after normalising it, to the address it
     * was given and to the stamp's id, as strings. Mastodon does, and it turns
     * "?target=https%3A%2F%2F..." into "?target=https://...": it never accepted a stamp
     * whose address held a percent-encoded address in its query string.
     *
     * @param string $interactionTarget The URI of the quoted post
     * @param string $interactingObject The URI of the quoting post
     * @return string The stamp URL
     */
    public static function buildQuoteStampUrl(string $interactionTarget, string $interactingObject): string
    {
        return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'activitypub/quote-stamp/'
            . self::base64UrlEncode($interactionTarget) . '/'
            . self::base64UrlEncode($interactingObject) . '/'
            . self::quoteStampSignature($interactionTarget, $interactingObject);
    }

    /**
     * The address of a stamp as it was made before stamps had the address above. Stamps
     * with such an address were given out and are still asked for; their id stays as it was.
     *
     * @param string $interactionTarget The URI of the quoted post
     * @param string $interactingObject The URI of the quoting post
     * @return string The stamp URL
     */
    public static function buildLegacyQuoteStampUrl(string $interactionTarget, string $interactingObject): string
    {
        return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'activitypub/quote-stamp'
            . '?target=' . urlencode($interactionTarget)
            . '&object=' . urlencode($interactingObject)
            . '&sig=' . self::quoteStampSignature($interactionTarget, $interactingObject);
    }

    /**
     * The HMAC that makes a stamp's address one that only this site can have made
     *
     * @param string $interactionTarget The URI of the quoted post
     * @param string $interactingObject The URI of the quoting post
     * @return string 64 hex characters
     */
    public static function quoteStampSignature(string $interactionTarget, string $interactingObject): string
    {
        $secret = (string) \Idno\Core\Idno::site()->config()->site_secret;
        if ($secret === '') {
            throw new \Idno\Exceptions\TechnicalException('The site has no site_secret, so no quote stamp can be made or checked.');
        }

        return hash_hmac('sha256', $interactionTarget . "\n" . $interactingObject, $secret);
    }

    /**
     * The QuoteAuthorization stamp itself (FEP-044f): the document a third server reads
     * to check that the author of the quoted post approved the quote.
     *
     * @param Entity $quoted            The quoted post, which is this site's
     * @param string $interactingObject The URI of the quoting post
     * @param string $id                The stamp's address, as it was given out
     *
     * @return array The QuoteAuthorization document, with the quoted post's author as `attributedTo`
     */
    public static function buildQuoteAuthorization(Entity $quoted, string $interactingObject, string $id): array
    {
        return [
            '@context'          => self::CONTEXT_WITH_QUOTES,
            'id'                => $id,
            'type'              => 'QuoteAuthorization',
            'attributedTo'      => $quoted->getActivityPubActorID(),
            'interactingObject' => $interactingObject,
            'interactionTarget' => $quoted->publicId(),
        ];
    }

    /**
     * Unpadded base64url (RFC 4648, section 5): letters, digits, "-" and "_" only
     *
     * @param string $value The raw value to encode
     *
     * @return string The value as unpadded base64url text
     */
    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param string $value Unpadded base64url text
     * @return string|null The decoded value, or null if this is not unpadded base64url
     */
    public static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || self::base64UrlEncode($decoded) !== $value) {
            return null;
        }

        return $decoded;
    }

    /**
     * Wrap an object in an activity.
     *
     * @param string    $type   Activity type (Create, Update, Delete, etc.)
     * @param User|null $actor  The actor performing the activity
     * @param array     $object The object of the activity
     * @param string    $id     Activity ID; one is made from the actor's address when empty
     * @param string    $published When the activity was published, as RFC 3339; the time of the call when empty
     * @return array ActivityPub activity
     */
    public static function wrapActivity(string $type, ?User $actor, array $object, string $id = '', string $published = ''): array
    {
        $actorId = $actor ? $actor->getActivityPubActorID() : '';

        $activity = [
            '@context'  => self::CONTEXT_WITH_QUOTES,
            'id'        => $id ?: ($actorId . '#activity-' . md5(time() . mt_rand())),
            'type'      => $type,
            'actor'     => $actorId,
            'published' => $published !== '' ? $published : date(\DateTime::RFC3339),
            'object'    => $object,
        ];

        // Inherit addressing from object if available
        if (!empty($object['to'])) {
            $activity['to'] = $object['to'];
        }
        if (!empty($object['cc'])) {
            $activity['cc'] = $object['cc'];
        }

        return $activity;
    }
}
