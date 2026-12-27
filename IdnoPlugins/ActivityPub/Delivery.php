<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Core\Webservice;
use Idno\Entities\User;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;

/**
 * Handles delivery of ActivityPub activities to remote inboxes.
 */
class Delivery
{

    /**
     * Deliver a signed activity to a specific remote inbox.
     *
     * @param User   $user     The local user sending the activity (used for signing)
     * @param array  $activity The activity to deliver
     * @param string $inboxUrl Target inbox URL
     * @return bool True if delivery succeeded (HTTP 2xx response)
     */
    public static function deliver(User $user, array $activity, string $inboxUrl): bool
    {
        // Nothing is delivered in the name of a banned member but the Delete of a post that was taken down (a Delete is queued as nobody, so a ban made after it was queued does not drop it)
        if ($user->isBanned() && ($activity['type'] ?? '') !== 'Delete') {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: This member is banned; nothing is delivered in their name');
            return false;
        }

        // A private site sends nothing, whenever the delivery was queued
        if (!Main::federates()) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: This site is private; nothing is delivered');
            return false;
        }

        if (empty($inboxUrl) || !filter_var($inboxUrl, FILTER_VALIDATE_URL)) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid inbox URL for delivery: ' . $inboxUrl);
            return false;
        }

        $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Failed to JSON-encode activity for delivery');
            return false;
        }

        $keyId = $user->getPublicKey()['id'];
        $privateKey = $user->getPrivateKey();

        if (empty($privateKey)) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: No private key available for user ' . $user->getHandle());
            return false;
        }

        $headers = HTTPSignature::sign($privateKey, $keyId, $inboxUrl, $body);
        if (empty($headers)) {
            return false;
        }

        try {
            $response = Webservice::safeSend('post', $inboxUrl, $body, $headers);

            $httpCode = $response['response'] ?? 0;

            if ($httpCode >= 200 && $httpCode < 300) {
                \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Successfully delivered to ' . $inboxUrl . ' (HTTP ' . $httpCode . ')');
                return true;
            }

            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Delivery to ' . $inboxUrl . ' returned HTTP ' . $httpCode);
            return false;

        } catch (\Exception $e) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Exception during delivery to ' . $inboxUrl . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Enqueue delivery of an activity to all of a user's followers' inboxes. With the
     * asynchronous queue the worker makes the deliveries. Without it the queue runs each one
     * at once, so they are all made here, inside the request, before this returns: that is
     * logged as one warning for the activity, with the number of inboxes.
     *
     * @param User  $user     The local user whose followers should receive the activity
     * @param array $activity The activity to deliver
     */
    public static function deliverToFollowers(User $user, array $activity): void
    {
        // Nothing new goes out in the name of a banned member: only the Delete of a post, which takes content back
        if ($user->isBanned() && ($activity['type'] ?? '') !== 'Delete') {
            return;
        }

        // Nothing leaves a private site
        if (!Main::federates()) {
            return;
        }

        $inboxes = ActivityPubFollower::getUniqueInboxesForUser($user);

        if (empty($inboxes)) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: No follower inboxes for user ' . $user->getHandle());
            return;
        }

        if (Main::deliversInBackground()) {
            \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Queueing delivery to ' . count($inboxes) . ' inbox(es) for user ' . $user->getHandle());
        } else {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: Delivering to ' . count($inboxes) . ' inbox(es) for user ' . $user->getHandle()
                . ' inside this request, which waits for each of them, because the asynchronous event queue is not enabled.'
                . " Set event_queue = 'AsynchronousQueue' and run the queue worker to deliver in the background."
            );
        }

        foreach ($inboxes as $inbox) {
            \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
                'user_id'  => $user->getID(),
                'activity' => $activity,
                'inbox'    => $inbox,
            ], ($activity['type'] ?? '') === 'Delete' || $user->isBanned() ? false : $user->getID()); // (an event queued as a banned member is dropped when it runs, and the Delete of a post must still go out when its author is banned after it was queued: it needs no one's session, deliver() signs it)
        }
    }

    /**
     * Tell the servers of a local account's followers that the actor is gone: ONE Delete whose object is the actor, signed with the account's key and
     * sent to each follower's inbox (a shared inbox once for each server). The deliveries are SIGNED HERE and queued as they are to be sent (the inbox, the
     * body and the signed headers), so they need neither the account nor its key when a worker runs them: the account is deleted by then. Then the
     * account's follower records are removed once the deliveries are handed over. With the synchronous queue the deliveries are made after the response. Nothing is sent when the account has no key (it never federated) or no followers.
     *
     * A signature is dated when it is made, and the servers that receive it accept a date within twelve hours: a queue that is not worked for longer than
     * that has these deliveries refused.
     *
     * @param User $user The account that is being deleted
     * @return int How many deliveries were queued
     */
    public static function announceActorDeleted(User $user): int
    {
        $queued  = 0;
        // A private site sends nothing, the Delete of an actor included; the follower records are still removed below
        $inboxes = Main::federates() ? ActivityPubFollower::getUniqueInboxesForUser($user) : [];
        $send    = [];
        if (!empty($inboxes) && !empty($user->privateKey)) {
            $actorId  = $user->getActivityPubActorID();
            $keyId    = $actorId . '#main-key';
            $body     = json_encode(ActivityBuilder::buildActorDelete($user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach ($inboxes as $inbox) {
                if ($body === false || !filter_var($inbox, FILTER_VALIDATE_URL)) {
                    continue;
                }
                $headers = HTTPSignature::sign((string) $user->privateKey, $keyId, $inbox, $body);
                if (!empty($headers)) {
                    $send[] = ['inbox' => $inbox, 'body' => $body, 'headers' => $headers];
                }
            }
        }
        // The follower records are removed only once the deliveries are handed over (queued, or with the synchronous queue actually run): if a queue write
        // fails they are kept, and nothing sends the Delete again (with the synchronous queue "handed over" means attempted)
        $handOver = static function () use ($send, $user, &$queued): void {
            $all = true;
            foreach ($send as $delivery) {
                if (\Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver-signed', $delivery, false) !== false) {
                    $queued++;
                } else {
                    $all = false;
                }
            }
            if ($all) {
                ActivityPubFollower::removeForUser($user);
            }
        };
        if (\Idno\Core\Idno::site()->queue()->isAsynchronous()) {
            $handOver();
        } else {
            // With no worker the deliveries are made at once: not inside the administrator's request, which has other things to do
            \Idno\Core\AfterResponse::later($handOver);
        }

        return $queued;
    }

    /**
     * Send a body that has been signed already (see announceActorDeleted()) to an inbox. Whether the server took it (HTTP 2xx).
     *
     * @param string $inboxUrl The inbox to post to
     * @param string $body     The request body, as it was signed
     * @param array  $headers  The signed header lines
     * @return bool True when the server answered with HTTP 2xx
     */
    public static function deliverSigned(string $inboxUrl, string $body, array $headers): bool
    {
        // A private site sends nothing, whenever the delivery was queued
        if (!Main::federates()) {
            return false;
        }

        if (!filter_var($inboxUrl, FILTER_VALIDATE_URL)) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid inbox URL for delivery: ' . $inboxUrl);
            return false;
        }
        try {
            $response = Webservice::safeSend('post', $inboxUrl, $body, $headers);
            $httpCode = $response['response'] ?? 0;
            if ($httpCode >= 200 && $httpCode < 300) {
                return true;
            }
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Delivery to ' . $inboxUrl . ' returned HTTP ' . $httpCode);
        } catch (\Exception $e) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Exception during delivery to ' . $inboxUrl . ': ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Deliver an activity to a single inbox immediately (synchronous).
     * Used for Accept responses to Follow requests where timely delivery matters.
     *
     * @param User   $user     The local user
     * @param array  $activity The activity to deliver
     * @param string $inboxUrl Target inbox URL
     * @return bool True if delivery succeeded (HTTP 2xx response)
     */
    public static function deliverNow(User $user, array $activity, string $inboxUrl): bool
    {
        return self::deliver($user, $activity, $inboxUrl);
    }
}
