<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Entities\User;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;

/**
 * Processes incoming ActivityPub activities received at inbox endpoints.
 * All processing is synchronous as per the requirements.
 */
class ActivityHandler
{

    /**
     * Handle an incoming activity.
     *
     * @param string      $rawBody   Raw JSON request body
     * @param array       $headers   Normalized request headers (lowercase keys)
     * @param string      $method    HTTP method
     * @param string      $path      Request path
     * @param string|null $targetHandle Optional: the handle of the target user (for per-user inbox)
     * @return array ['status' => HTTP status code, 'body' => response body]
     */
    public static function handle(string $rawBody, array $headers, string $method, string $path, ?string $targetHandle = null): array
    {
        // A private site has no inboxes. Refused before anything is asked of the sender
        if (!Main::federates()) {
            return ['status' => 404, 'body' => json_encode(['error' => 'Not found'])];
        }

        // Parse the activity
        $activity = json_decode($rawBody, true);
        if (empty($activity) || !is_array($activity) || empty($activity['type']) || !is_string($activity['type'])) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Invalid activity body (length=' . strlen($rawBody) . '): ' .
                substr($rawBody, 0, 200)
            );
            return ['status' => 400, 'body' => json_encode(['error' => 'Invalid activity'])];
        }

        // The actor is an address, or an object with one as its id. From here on it is that
        // address, or an empty text when the activity names no actor that way.
        $activity['actor'] = self::actorAddress($activity['actor'] ?? null);
        $from = $activity['actor'] !== '' ? $activity['actor'] : 'unknown';

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: Received ' . $activity['type'] . ' activity from ' .
            $from . ' id=' . (is_string($activity['id'] ?? null) ? $activity['id'] : 'none')
        );

        // Verify HTTP signature
        if (!self::verifySignature($headers, $rawBody, $method, $path, $activity)) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Signature verification FAILED for ' . $activity['type'] . ' from ' . $from
            );
            return ['status' => 401, 'body' => json_encode(['error' => 'Invalid signature'])];
        }

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: Signature verified for ' . $activity['type'] . ' from ' . $from
        );

        // Route by activity type
        $type = $activity['type'];
        switch ($type) {
            case 'Follow':
                return self::handleFollow($activity, $targetHandle);

            case 'Undo':
                return self::handleUndo($activity);

            case 'Delete':
                return self::handleDelete($activity);

            case 'QuoteRequest':
                return self::handleQuoteRequest($activity);

            case 'Accept':
                // We don't currently initiate follows, so just acknowledge
                return ['status' => 200, 'body' => ''];

            case 'Reject':
                // Acknowledged but not acted on for now
                return ['status' => 200, 'body' => ''];

            default:
                \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Unhandled activity type: ' . $type);
                return ['status' => 202, 'body' => ''];
        }
    }

    /**
     * The address of the actor an activity names: the value itself, or the `id` of an
     * embedded actor.
     *
     * @param mixed $actor The activity's `actor`
     * @return string The address, or an empty text for anything else
     */
    private static function actorAddress($actor): string
    {
        if (is_array($actor)) {
            $actor = $actor['id'] ?? null;
        }

        return is_string($actor) ? $actor : '';
    }

    /**
     * Verify the HTTP signature on an incoming request, and that it is the signature of the
     * actor the activity names.
     *
     * The signature is checked with the key it names, read from the document at the address
     * of the actor that key belongs to (RemoteActor::fetchKey()). That actor must be the
     * activity's actor, the same address exactly: a key says nothing about any other
     * account, on its own server or elsewhere.
     *
     * @param array  $headers  Normalized request headers
     * @param string $body     Raw request body
     * @param string $method   HTTP method
     * @param string $path     Request path
     * @param array  $activity Parsed activity, whose `actor` is an address or an empty text
     * @return bool
     */
    private static function verifySignature(array $headers, string $body, string $method, string $path, array $activity): bool
    {
        if (empty($headers['signature'])) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: No signature on incoming request');
            return false;
        }

        // Parse the signature to get keyId
        $sigParams = HTTPSignature::parseSignatureHeader($headers['signature']);
        if (!$sigParams || empty($sigParams['keyId'])) {
            return false;
        }

        // Nothing is fetched for an activity that names no actor: no key could be its actor's
        if ($activity['actor'] === '') {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: The activity names no actor');
            return false;
        }

        // Try to resolve the local target user for signed key fetching.
        // This is needed for remote instances that require authorized fetch.
        $localUser = null;
        $object = $activity['object'] ?? '';
        $targetActorId = is_array($object) ? ($object['id'] ?? '') : $object;
        if (!empty($targetActorId) && is_string($targetActorId)) {
            $localUser = self::resolveLocalUser($targetActorId);
            if ($localUser === false) {
                $localUser = null;
            }
        }

        // Fetch the key, from the document of the actor it belongs to (using signed GET when possible)
        \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Fetching public key for ' . $sigParams['keyId']);
        $key = RemoteActor::fetchKey($sigParams['keyId'], $localUser);
        if (!$key) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Could not fetch public key for ' . $sigParams['keyId']);
            return false;
        }

        $result = HTTPSignature::verify($key['publicKeyPem'], $headers, $body, $method, $path);
        if (!$result) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Signature crypto verification failed for keyId=' . $sigParams['keyId'] .
                ' method=' . $method . ' path=' . $path
            );
            return false;
        }

        // The key speaks for the actor that publishes it and for nobody else, so that actor
        // must be the one the activity names: the same address, not merely the same server.
        if ($key['actor'] !== $activity['actor']) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: The key ' . $sigParams['keyId'] . ' belongs to ' . $key['actor'] .
                ', not to the actor of the activity, ' . $activity['actor']
            );
            return false;
        }

        return true;
    }

    /**
     * Handle an incoming Follow activity.
     *
     * @param array       $activity     The Follow activity
     * @param string|null $targetHandle Expected target user handle (from URL)
     * @return array
     */
    private static function handleFollow(array $activity, ?string $targetHandle = null): array
    {
        $actorUri = $activity['actor'] ?? '';
        $object = $activity['object'] ?? '';

        // The object of a Follow is the actor being followed (our user)
        if (empty($actorUri) || empty($object)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor or object'])];
        }

        // Resolve the local user being followed
        $targetActorId = is_string($object) ? $object : ($object['id'] ?? '');
        $user = self::resolveLocalUser($targetActorId);

        if (!$user) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Follow target not found: ' . $targetActorId);
            return ['status' => 404, 'body' => json_encode(['error' => 'User not found'])];
        }

        // Validate against expected handle if provided
        if ($targetHandle && strtolower($user->getHandle()) !== strtolower($targetHandle)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Target mismatch'])];
        }

        // Fetch remote actor data (needed for both new and duplicate follows)
        $actorData = self::fetchVerifiedActor($actorUri);
        if (!$actorData) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Could not resolve remote actor: ' . $actorUri);
            return ['status' => 400, 'body' => json_encode(['error' => 'Could not resolve actor'])];
        }

        // Check for existing follower record (idempotent).
        // Re-send the Accept in case the remote server never received it
        // (e.g. the original delivery failed or was lost).
        $existing = ActivityPubFollower::getByActorAndUser($actorUri, $user->getUUID());
        if ($existing) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Duplicate Follow from ' . $actorUri . ' — re-sending Accept');
            self::sendAccept($activity, $user, $actorData['inbox']);
            return ['status' => 200, 'body' => ''];
        }

        // Create follower record
        $follower = new ActivityPubFollower();
        $follower->actor_uri = $actorData['id'];
        $follower->actor_inbox = $actorData['inbox'];
        $follower->actor_shared_inbox = $actorData['sharedInbox'];
        $follower->user_uuid = $user->getUUID();
        $follower->actor_handle = $actorData['handle'];
        $follower->actor_name = $actorData['name'];
        $follower->actor_icon = $actorData['icon'];
        $follower->actor_public_key = $actorData['publicKey']['publicKeyPem'] ?? null;
        $follower->follow_activity_id = $activity['id'] ?? '';
        $follower->setAccess('PUBLIC');

        if (!$follower->save(true)) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Failed to save follower record for ' . $actorUri);
            return ['status' => 500, 'body' => json_encode(['error' => 'Internal error'])];
        }

        \Idno\Core\Idno::site()->logging()->info('ActivityPub: New follower ' . $actorData['handle'] . ' for user ' . $user->getHandle());

        // Auto-accept: deliver Accept to the remote actor's inbox
        self::sendAccept($activity, $user, $actorData['inbox']);

        return ['status' => 202, 'body' => ''];
    }

    /**
     * Fetch the document of the actor whose signature was verified, for what a handler needs
     * of it (its inbox, its name).
     *
     * The signature settled who sent the activity. This is another request, and what
     * answers it is that actor only if it says so: RemoteActor::fetch() also accepts a
     * document that names the address a redirect led to, which may be anybody's. So the
     * document's `id` must be the verified actor, the same address exactly, or nothing of
     * it is used.
     *
     * @param string    $actorUri The activity's actor, as verifySignature() accepted it
     * @param User|null $asUser   Optional local user whose key signs the request
     * @return array|false
     */
    private static function fetchVerifiedActor(string $actorUri, ?User $asUser = null)
    {
        $actorData = RemoteActor::fetch($actorUri, $asUser);
        if (!$actorData) {
            return false;
        }
        if ($actorData['id'] !== $actorUri) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: The address of ' . $actorUri . ' now answers as another actor, ' . $actorData['id']
            );
            return false;
        }

        return $actorData;
    }

    /**
     * Send an Accept activity in response to a Follow.
     * Delivers synchronously so the remote server receives the Accept
     * promptly, then also enqueues a backup delivery via the async pipeline.
     *
     * @param array  $followActivity The original Follow activity
     * @param User   $user           The local user accepting the follow
     * @param string $targetInbox    The remote actor's inbox URL
     */
    private static function sendAccept(array $followActivity, User $user, string $targetInbox): void
    {
        $acceptActivity = ActivityBuilder::buildAccept($followActivity, $user);

        // Deliver synchronously first — timely Accept delivery is important
        // for implementations like Ghost that check follow state on reload.
        $delivered = Delivery::deliverNow($user, $acceptActivity, $targetInbox);

        if ($delivered) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Accept delivered synchronously to ' . $targetInbox);
        } else {
            // Synchronous delivery failed — fall back to async queue.
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Synchronous Accept delivery failed, falling back to queue for ' . $targetInbox);
            \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
                'user_uuid' => $user->getUUID(),
                'activity'  => $acceptActivity,
                'inbox'     => $targetInbox,
            ], $user->getUUID());
        }
    }

    /**
     * Handle an incoming Undo activity.
     *
     * @param array $activity The Undo activity
     * @return array
     */
    private static function handleUndo(array $activity): array
    {
        $actorUri = $activity['actor'] ?? '';
        $object = $activity['object'] ?? [];

        if (empty($actorUri)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor'])];
        }

        // Determine what's being undone
        $objectType = '';
        if (is_string($object)) {
            // Object is just an ID - we need to figure out what it is
            // Most commonly this is an Undo of a Follow
            $objectType = 'Follow'; // Assume Follow for now
        } elseif (is_array($object)) {
            $objectType = $object['type'] ?? '';
        }

        if ($objectType === 'Follow') {
            return self::handleUndoFollow($actorUri, $object);
        }

        \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Unhandled Undo type: ' . $objectType);
        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an Undo Follow (unfollow).
     *
     * @param string       $actorUri The actor who is unfollowing
     * @param array|string $object   The Follow activity being undone
     * @return array
     */
    private static function handleUndoFollow(string $actorUri, $object): array
    {
        // Determine the target user
        $targetActorId = '';
        if (is_array($object) && !empty($object['object'])) {
            $targetActorId = is_string($object['object']) ? $object['object'] : ($object['object']['id'] ?? '');
        }

        if (!empty($targetActorId)) {
            $user = self::resolveLocalUser($targetActorId);
            if ($user) {
                $follower = ActivityPubFollower::getByActorAndUser($actorUri, $user->getUUID());
                if ($follower) {
                    $follower->delete();
                    \Idno\Core\Idno::site()->logging()->info('ActivityPub: Unfollowed by ' . $actorUri . ' on user ' . $user->getHandle());
                }
            }
        } else {
            // No target specified - remove all follower records for this actor
            $count = ActivityPubFollower::removeByActor($actorUri);
            \Idno\Core\Idno::site()->logging()->info('ActivityPub: Removed ' . $count . ' follower record(s) for actor ' . $actorUri);
        }

        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an incoming Delete activity.
     *
     * @param array $activity The Delete activity
     * @return array
     */
    private static function handleDelete(array $activity): array
    {
        $actorUri = $activity['actor'] ?? '';

        if (empty($actorUri)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor'])];
        }

        $object = $activity['object'] ?? '';
        $objectId = is_string($object) ? $object : ($object['id'] ?? '');

        // If the actor is deleting themselves
        if ($objectId === $actorUri) {
            $count = ActivityPubFollower::removeByActor($actorUri);
            \Idno\Core\Idno::site()->logging()->info('ActivityPub: Actor ' . $actorUri . ' deleted themselves, removed ' . $count . ' follower record(s)');
        }

        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an incoming QuoteRequest activity (FEP-044f).
     * Auto-accepts a request to quote a public post and sends back an Accept with a stamp URL.
     *
     * @param array $activity The QuoteRequest activity
     * @return array
     */
    private static function handleQuoteRequest(array $activity): array
    {
        $actorUri = ActivityBuilder::idOf($activity['actor'] ?? '');

        if (empty($actorUri) || empty($activity['object'])) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor or object'])];
        }
        if (ActivityBuilder::idOf($activity['instrument'] ?? '') === '') {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: QuoteRequest missing instrument (quoting post URI)');
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing instrument'])];
        }

        $accepted = self::acceptQuoteRequest($activity);
        if (!$accepted) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: QuoteRequest for a post that cannot be quoted: ' . ActivityBuilder::idOf($activity['object']));
            return ['status' => 404, 'body' => json_encode(['error' => 'Quoted post not found'])];
        }
        $user = $accepted['user'];

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: QuoteRequest from ' . $actorUri .
            ' to quote ' . $accepted['accept']['object']['object'] .
            ' with post ' . $accepted['accept']['object']['instrument'] . ' — auto-approving'
        );

        // Fetch the remote actor's inbox for delivery
        $remoteActor = self::fetchVerifiedActor($actorUri, $user);
        if (!$remoteActor) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Could not resolve QuoteRequest actor: ' . $actorUri);
            return ['status' => 202, 'body' => ''];
        }

        $inbox = $remoteActor['inbox'] ?? '';
        if (!empty($inbox)) {
            \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
                'user_uuid' => $user->getUUID(),
                'activity'  => $accepted['accept'],
                'inbox'     => $inbox,
            ], $user->getUUID());
        }

        return ['status' => 202, 'body' => ''];
    }

    /**
     * The answer to a QuoteRequest (FEP-044f): the Accept, whose "result" is the address of
     * the stamp, and the member in whose name it is sent. Nothing is sent or stored here.
     *
     * A request is accepted only for a post of this site that other servers may have (see
     * ActivityBuilder::isFederated()), and a quoting post with an http or https address. The
     * stamp names the quoted post by its id, which is what a server that fetches the post
     * knows it by, whatever address the request used.
     *
     * @param array $activity The QuoteRequest activity
     * @return array|null ['user' => User, 'accept' => array], or null if the request is not accepted
     */
    public static function acceptQuoteRequest(array $activity): ?array
    {
        $quotedPostId = ActivityBuilder::idOf($activity['object'] ?? '');
        $quotingPostUri = \Idno\Core\UrlValidator::httpUrl(ActivityBuilder::idOf($activity['instrument'] ?? ''));

        if ($quotedPostId === '' || $quotingPostUri === '' || ActivityBuilder::idOf($activity['actor'] ?? '') === '') {
            return null;
        }

        $entity = \Idno\Common\Entity::getByUUID($quotedPostId);
        if (!ActivityBuilder::isFederated($entity)) {
            return null;
        }

        $user = $entity->getOwner();
        $stampUrl = ActivityBuilder::buildQuoteStampUrl($entity->getUUID(), $quotingPostUri);

        $request = $activity;
        $request['object'] = $entity->getUUID();
        $request['instrument'] = $quotingPostUri;

        return ['user' => $user, 'accept' => ActivityBuilder::buildQuoteAccept($request, $user, $stampUrl)];
    }

    /**
     * Resolve a local user from an ActivityPub actor ID.
     *
     * @param string $actorId ActivityPub actor ID (e.g., https://example.com/actor/username)
     * @return User|false
     */
    private static function resolveLocalUser(string $actorId)
    {
        $user = self::findLocalUser($actorId);

        // A banned member takes part in nothing: no follows are accepted for them
        return ($user instanceof User && ($user->isBanned() || $user->isClosed())) ? false : $user;
    }

    /**
     * @param string $actorId
     * @return User|false
     */
    private static function findLocalUser(string $actorId)
    {
        $siteUrl = \Idno\Core\Idno::site()->config()->getDisplayURL();

        // Try to extract handle from actor URL pattern: {siteUrl}actor/{handle}
        $actorPrefix = $siteUrl . 'actor/';
        if (strpos($actorId, $actorPrefix) === 0) {
            $handle = substr($actorId, strlen($actorPrefix));
            $handle = rtrim($handle, '/');
            return User::getByHandle($handle);
        }

        // A member's actor has no other address (User::getActivityPubActorID()), so anything
        // else names nobody here. Never look by listing members: this runs for a request
        // whose signature has not been checked yet.
        return false;
    }
}
