<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Entities\User;
use Idno\Http\Page\LogText;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;
use Symfony\Component\HttpFoundation\Request;

/**
 * Processes incoming ActivityPub activities received at inbox endpoints.
 * All processing is synchronous as per the requirements.
 */
class ActivityHandler
{

    /**
     * Handle an incoming activity.
     *
     * @param Request     $request      The POST to an inbox, as received: its body is read here, once
     * @param string|null $targetHandle Optional: the handle of the target user (for per-user inbox)
     * @return array ['status' => HTTP status code, 'body' => response body]
     */
    public static function handle(Request $request, ?string $targetHandle = null): array
    {
        // A private site has no inboxes. Refused before anything is asked of the sender
        if (!Main::federates()) {
            return ['status' => 404, 'body' => json_encode(['error' => 'Not found'])];
        }

        // Parse the activity
        $rawBody = $request->getContent();
        $activity = json_decode($rawBody, true);
        if (!is_array($activity) || empty($activity['type'])) {
            // Never the body itself: it is anyone's
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid activity body (length=' . strlen($rawBody) . ')');
            return ['status' => 400, 'body' => json_encode(['error' => 'Invalid activity'])];
        }

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: Received ' . self::forLog($activity['type']) . ' activity from ' .
            self::forLog($activity['actor'] ?? 'unknown') . ' id=' . self::forLog($activity['id'] ?? 'none')
        );

        // Verify HTTP signature. What comes back is the signer's actor document, read at its own
        // address while verifying: the handlers use it, and never fetch the actor again.
        $actorData = self::verifySignature($request, $activity);
        if (!$actorData) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Signature verification FAILED for ' . self::forLog($activity['type']) .
                ' from ' . self::forLog($activity['actor'] ?? 'unknown')
            );
            return ['status' => 401, 'body' => json_encode(['error' => 'Invalid signature'])];
        }

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: Signature verified for ' . self::forLog($activity['type']) .
            ' from ' . self::forLog($activity['actor'] ?? 'unknown')
        );

        // The signature named this actor (an actor given as an object is named by its id), so the
        // handlers below see its address as text
        $activity['actor'] = ActivityBuilder::idOf($activity['actor'] ?? '');

        // Route by activity type
        $type = $activity['type'];
        switch ($type) {
            case 'Follow':
                return self::handleFollow($activity, $actorData, $targetHandle);

            case 'Undo':
                return self::handleUndo($activity);

            case 'Delete':
                return self::handleDelete($activity);

            case 'QuoteRequest':
                return self::handleQuoteRequest($activity, $actorData);

            case 'Accept':
                // We don't currently initiate follows, so just acknowledge
                return ['status' => 200, 'body' => ''];

            case 'Reject':
                // Acknowledged but not acted on for now
                return ['status' => 200, 'body' => ''];

            default:
                \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Unhandled activity type: ' . self::forLog($type));
                return ['status' => 202, 'body' => ''];
        }
    }

    /**
     * Verify the HTTP signature on an incoming request.
     *
     * The key is read from the document of the actor that publishes it (RemoteActor::fetchKey()),
     * and that actor must be the activity's actor: the same address exactly, so one account of a
     * server cannot act as another, and an activity relayed or forwarded by a server other than its
     * actor's is refused.
     *
     * @param Request $request  The request as received
     * @param array   $activity Parsed activity
     * @return array|false The verified actor's document, as RemoteActor::fetch() describes it, or false
     */
    private static function verifySignature(Request $request, array $activity)
    {
        $headers = HTTPSignature::headersOf($request);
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
        $actor = ActivityBuilder::idOf($activity['actor'] ?? '');
        if ($actor === '') {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: The activity names no actor');
            return false;
        }

        // Try to resolve the local target user for signed key fetching.
        // This is needed for remote instances that require authorized fetch.
        $localUser = null;
        $targetActorId = ActivityBuilder::idOf($activity['object'] ?? '');
        if ($targetActorId !== '') {
            $localUser = self::resolveLocalUser($targetActorId);
            if ($localUser === false) {
                $localUser = null;
            }
        }

        // Fetch the key, from the document of the actor it belongs to (using signed GET when possible)
        \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Fetching public key for ' . self::forLog($sigParams['keyId']));
        $key = RemoteActor::fetchKey($sigParams['keyId'], $localUser);
        if (!$key) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Could not fetch public key for ' . self::forLog($sigParams['keyId']));
            return false;
        }

        $result = HTTPSignature::verify($key['publicKeyPem'], $request);
        if (!$result) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Signature crypto verification failed for keyId=' . self::forLog($sigParams['keyId']) .
                ' method=' . self::forLog($request->getRealMethod()) . ' path=' . self::forLog($request->getRequestUri())
            );
            return false;
        }

        // The key speaks for the actor that publishes it and for nobody else, so that actor
        // must be the one the activity names: the same address, not merely the same server.
        if ($key['actor'] !== $actor) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: The key ' . self::forLog($sigParams['keyId']) . ' belongs to ' . self::forLog($key['actor']) .
                ', not to the actor of the activity, ' . self::forLog($actor)
            );
            return false;
        }

        return $key['document'];
    }

    /**
     * Handle an incoming Follow activity.
     *
     * @param array       $activity     The Follow activity
     * @param array       $actorData    The verified actor's document, read while verifying the signature
     * @param string|null $targetHandle Expected target user handle (from URL)
     * @return array The response to send: ['status' => HTTP status code, 'body' => response body]
     */
    private static function handleFollow(array $activity, array $actorData, ?string $targetHandle = null): array
    {
        $actorUri = $activity['actor'] ?? '';
        $object = $activity['object'] ?? '';

        // The object of a Follow is the actor being followed (our user)
        if (empty($actorUri) || empty($object)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor or object'])];
        }

        // Resolve the local user being followed
        $targetActorId = ActivityBuilder::idOf($object);
        if ($targetActorId === '') {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor or object'])];
        }
        $user = self::resolveLocalUser($targetActorId);

        if (!$user) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Follow target not found: ' . self::forLog($targetActorId));
            return ['status' => 404, 'body' => json_encode(['error' => 'User not found'])];
        }

        // Validate against expected handle if provided
        if ($targetHandle && strtolower($user->getHandle()) !== strtolower($targetHandle)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Target mismatch'])];
        }

        // The actor's document was read at its own address while the signature was verified, and is
        // used as it was: the actor is not fetched again, so what is stored is the actor that signed
        if (empty($actorData['inbox']) || !is_string($actorData['inbox'])) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: The actor ' . self::forLog($actorUri) . ' has no inbox');
            return ['status' => 400, 'body' => json_encode(['error' => 'Could not resolve actor'])];
        }

        // Check for existing follower record (idempotent).
        // Re-send the Accept in case the remote server never received it
        // (e.g. the original delivery failed or was lost).
        $existing = ActivityPubFollower::getByActorAndUser($actorUri, $user);
        if ($existing) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Duplicate Follow from ' . self::forLog($actorUri) . ' — re-sending Accept');
            self::sendAccept($activity, $user, $actorData['inbox']);
            return ['status' => 200, 'body' => ''];
        }

        // Create follower record
        $follower = new ActivityPubFollower();
        $follower->actor_uri = $actorUri;
        $follower->actor_inbox = $actorData['inbox'];
        $follower->actor_shared_inbox = $actorData['sharedInbox'];
        $follower->user_id = $user->getID();
        $follower->actor_handle = $actorData['handle'];
        $follower->actor_name = $actorData['name'];
        $follower->actor_icon = $actorData['icon'];
        $follower->actor_public_key = $actorData['publicKey']['publicKeyPem'] ?? null;
        $follower->follow_activity_id = $activity['id'] ?? '';
        $follower->setAccess('PUBLIC');

        if (!$follower->save(true)) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Failed to save follower record for ' . self::forLog($actorUri));
            return ['status' => 500, 'body' => json_encode(['error' => 'Internal error'])];
        }

        \Idno\Core\Idno::site()->logging()->info('ActivityPub: New follower ' . self::forLog($actorData['handle']) . ' for user ' . $user->getHandle());

        // Auto-accept: deliver Accept to the remote actor's inbox
        self::sendAccept($activity, $user, $actorData['inbox']);

        return ['status' => 202, 'body' => ''];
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
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Accept delivered synchronously to ' . self::forLog($targetInbox));
        } else {
            // Synchronous delivery failed — fall back to async queue.
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Synchronous Accept delivery failed, falling back to queue for ' . self::forLog($targetInbox));
            \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
                'user_id'  => $user->getID(),
                'activity' => $acceptActivity,
                'inbox'    => $targetInbox,
            ], $user->getID());
        }
    }

    /**
     * Handle an incoming Undo activity.
     *
     * @param array $activity The Undo activity
     * @return array The response to send: ['status' => HTTP status code, 'body' => response body]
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

        \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Unhandled Undo type: ' . self::forLog($objectType));
        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an Undo Follow (unfollow).
     *
     * @param string       $actorUri The actor who is unfollowing
     * @param array|string $object   The Follow activity being undone
     * @return array The response to send: ['status' => HTTP status code, 'body' => response body]
     */
    private static function handleUndoFollow(string $actorUri, $object): array
    {
        // Determine the target user
        $targetActorId = '';
        if (is_array($object) && !empty($object['object'])) {
            $targetActorId = ActivityBuilder::idOf($object['object']);
        }

        if (!empty($targetActorId)) {
            $user = self::resolveLocalUser($targetActorId, true);
            if ($user) {
                $follower = ActivityPubFollower::getByActorAndUser($actorUri, $user);
                if ($follower) {
                    $follower->delete();
                    \Idno\Core\Idno::site()->logging()->info('ActivityPub: Unfollowed by ' . self::forLog($actorUri) . ' on user ' . $user->getHandle());
                }
            }
        } else {
            // No target specified - remove all follower records for this actor
            $count = ActivityPubFollower::removeByActor($actorUri);
            \Idno\Core\Idno::site()->logging()->info('ActivityPub: Removed ' . $count . ' follower record(s) for actor ' . self::forLog($actorUri));
        }

        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an incoming Delete activity.
     *
     * @param array $activity The Delete activity
     * @return array The response to send: ['status' => HTTP status code, 'body' => response body]
     */
    private static function handleDelete(array $activity): array
    {
        $actorUri = $activity['actor'] ?? '';

        if (empty($actorUri)) {
            return ['status' => 400, 'body' => json_encode(['error' => 'Missing actor'])];
        }

        $objectId = ActivityBuilder::idOf($activity['object'] ?? '');

        // If the actor is deleting themselves
        if ($objectId === $actorUri) {
            $count = ActivityPubFollower::removeByActor($actorUri);
            \Idno\Core\Idno::site()->logging()->info('ActivityPub: Actor ' . self::forLog($actorUri) . ' deleted themselves, removed ' . $count . ' follower record(s)');
        }

        return ['status' => 200, 'body' => ''];
    }

    /**
     * Handle an incoming QuoteRequest activity (FEP-044f).
     * Auto-accepts a request to quote a public post and sends back an Accept with a stamp URL.
     *
     * @param array $activity  The QuoteRequest activity
     * @param array $actorData The verified actor's document, read while verifying the signature
     * @return array The response to send: ['status' => HTTP status code, 'body' => response body]
     */
    private static function handleQuoteRequest(array $activity, array $actorData): array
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
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: QuoteRequest for a post that cannot be quoted: ' . self::forLog(ActivityBuilder::idOf($activity['object'])));
            return ['status' => 404, 'body' => json_encode(['error' => 'Quoted post not found'])];
        }
        $user = $accepted['user'];

        \Idno\Core\Idno::site()->logging()->info(
            'ActivityPub: QuoteRequest from ' . self::forLog($actorUri) .
            ' to quote ' . self::forLog($accepted['accept']['object']['object']) .
            ' with post ' . self::forLog($accepted['accept']['object']['instrument']) . ' — auto-approving'
        );

        // The inbox of the actor that signed, from its document as read while verifying
        $inbox = $actorData['inbox'] ?? '';
        if (!empty($inbox) && is_string($inbox)) {
            \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
                'user_id'  => $user->getID(),
                'activity' => $accepted['accept'],
                'inbox'    => $inbox,
            ], $user->getID());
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

        // the post's id as the site published it, or any address the site gives it
        $named = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class)->resolve($quotedPostId);
        $entity = $named !== null && $named->kind === \Idno\Identity\ResolvedRecord::ENTITY ? \Idno\Common\Entity::getByID($named->id) : false;
        if (!ActivityBuilder::isFederated($entity)) {
            return null;
        }

        $user = $entity->getOwner();
        $stampUrl = ActivityBuilder::buildQuoteStampUrl($entity->publicId(), $quotingPostUri);

        $request = $activity;
        $request['object'] = $entity->publicId();
        $request['instrument'] = $quotingPostUri;

        return ['user' => $user, 'accept' => ActivityBuilder::buildQuoteAccept($request, $user, $stampUrl)];
    }

    /**
     * A value another server sent, as it may appear in a log line: control characters replaced and the length bounded. A value that is
     * not text is named by its type.
     *
     * @param mixed $value The value another server sent
     * @return string The cleaned text, or the value's type in parentheses when it is not text
     */
    private static function forLog($value): string
    {
        return is_string($value) ? LogText::clean($value) : '(' . gettype($value) . ')';
    }

    /**
     * Resolve a local user from an ActivityPub actor ID. A member's actor is always
     * {site}actor/{handle} (User::getActivityPubActorID()), at the site's address or one it had before, so any other address names no member.
     *
     * @param string $actorId ActivityPub actor ID (e.g., https://example.com/actor/username)
     * @param bool   $forUndo Also accept a closed or banned member (an Undo only removes a record)
     * @return User|false The member the address names, or false when it names none or the member may not be followed
     */
    private static function resolveLocalUser(string $actorId, bool $forUndo = false)
    {
        $container = \Idno\Core\Idno::container();
        // An actor address of this site, on any address it has had: no other address names a member here (a profile address, a post's, another site's)
        $path = $container->get(\Idno\Legacy\LegacyIdentityAddresses::class)->current()->pathOn($actorId);
        if ($path === null || preg_match('#^/actor/[^/]+/?$#', $path) !== 1) {
            return false;
        }

        $named = $container->get(\Idno\Identity\RecordResolver::class)->resolve($actorId);
        $user = $named !== null && $named->kind === \Idno\Identity\ResolvedRecord::ENTITY ? \Idno\Common\Entity::getByID($named->id) : false;

        if (!$user instanceof User) {
            return false;
        }

        // an account that is being deleted, or a banned member, takes no follow; an Undo of one only removes a record, so it is taken for them too
        return $forUndo || (!$user->isClosed() && !$user->isBanned()) ? $user : false;
    }
}
