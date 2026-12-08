<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Core\Webservice;
use Idno\Entities\User;
use Idno\Http\Page\LogText;

/**
 * Fetches and parses remote ActivityPub actor profiles.
 */
class RemoteActor
{

    /**
     * Fetch a remote actor's profile by their ActivityPub ID.
     * Uses a signed GET when a local user is available, which is required by
     * instances that enable "authorized fetch" (secure mode).
     *
     * A document is taken only if it is the actor's own: its id must be the address asked for or,
     * after a redirect, the address that answered (see isOwnDocument()).
     *
     * @param string    $actorUri The remote actor's ID URI
     * @param User|null $asUser   Optional local user whose key signs the request
     * @return array|false Structured actor data, or false on failure
     */
    public static function fetch(string $actorUri, ?User $asUser = null)
    {
        if (empty($actorUri) || !filter_var($actorUri, FILTER_VALIDATE_URL)) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid actor URI: ' . LogText::clean($actorUri));
            return false;
        }

        // SSRF protection: block requests to private/reserved IP ranges
        if (!\Idno\Core\UrlValidator::isSafeUrl($actorUri)) {
            return false;
        }

        // Resolve a signing user: prefer the caller-supplied user, fall back to any local user
        if (!$asUser) {
            $asUser = self::getSigningUser();
        }

        try {
            $headers = [
                'Accept: application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            ];

            // Use a signed GET when we have a user with keys (required for authorized fetch)
            if ($asUser && $asUser->getPrivateKey()) {
                $keyId = $asUser->getPublicKey()['id'];
                $signedHeaders = HTTPSignature::signGet($asUser->getPrivateKey(), $keyId, $actorUri);
                // signGet includes its own Accept header; replace it with our more comprehensive one
                $signedHeaders = array_filter($signedHeaders, function ($h) {
                    return stripos($h, 'Accept:') !== 0;
                });
                $headers = array_merge($signedHeaders, $headers);
            }

            $response = self::fetchDocument($actorUri, $headers);

            if (empty($response['content']) || $response['response'] < 200 || $response['response'] >= 300) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Failed to fetch actor ' . LogText::clean($actorUri) . ' (HTTP ' . (int) ($response['response'] ?? 0) . ')');
                return false;
            }

            $data = json_decode($response['content'], true);
            if (!is_array($data) || empty($data['id']) || !is_string($data['id'])) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid actor document from ' . LogText::clean($actorUri));
                return false;
            }
            if (!self::isOwnDocument($data['id'], $actorUri, (string) ($response['effective_url'] ?? $actorUri))) {
                \Idno\Core\Idno::site()->logging()->warning(
                    'ActivityPub: The actor document from ' . LogText::clean($actorUri) . ' names another actor, ' . LogText::clean($data['id'])
                );
                return false;
            }

            // Extract shared inbox from endpoints
            $sharedInbox = null;
            if (!empty($data['endpoints']['sharedInbox'])) {
                $sharedInbox = $data['endpoints']['sharedInbox'];
            }

            // Extract icon URL
            $icon = null;
            if (!empty($data['icon'])) {
                if (is_string($data['icon'])) {
                    $icon = $data['icon'];
                } elseif (is_array($data['icon']) && !empty($data['icon']['url'])) {
                    $icon = $data['icon']['url'];
                }
            }

            // Build preferred handle
            $handle = $data['preferredUsername'] ?? '';
            $parsedUri = parse_url($data['id']);
            if ($handle && !empty($parsedUri['host'])) {
                $handle = $handle . '@' . $parsedUri['host'];
            }

            return [
                'id'            => $data['id'],
                'inbox'         => $data['inbox'] ?? null,
                'sharedInbox'   => $sharedInbox,
                'outbox'        => $data['outbox'] ?? null,
                'preferredUsername' => $data['preferredUsername'] ?? null,
                'name'          => $data['name'] ?? $data['preferredUsername'] ?? null,
                'handle'        => $handle,
                'icon'          => $icon,
                'summary'       => $data['summary'] ?? null,
                'url'           => $data['url'] ?? $data['id'],
                'publicKey'     => $data['publicKey'] ?? null,
                'followers'     => $data['followers'] ?? null,
                'following'     => $data['following'] ?? null,
            ];

        } catch (\Exception $e) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Exception fetching actor ' . LogText::clean($actorUri) . ': ' . LogText::clean($e->getMessage()));
            return false;
        }
    }

    /**
     * Whether an actor document is the one at its own address: its id, without a fragment, is the
     * address that was asked for or the address that answered after a redirect. A single trailing
     * slash is not a difference (https://a.example/users/b/ and https://a.example/users/b are the same
     * actor); anything else is, so a document cannot speak for an actor whose address it was not
     * fetched from.
     *
     * @param string $id        The document's id
     * @param string $requested The address that was fetched
     * @param string $answered  The address that answered, after any redirects
     */
    public static function isOwnDocument(string $id, string $requested, string $answered): bool
    {
        $normal = static function (string $address): string {
            return rtrim(preg_replace('/#.*$/s', '', $address), '/');
        };
        $id = $normal($id);

        return $id !== '' && ($id === $normal($requested) || $id === $normal($answered));
    }

    /**
     * Fetch a remote actor document, or the document that holds a key. The URL came from a remote
     * party, so the request is made by the client that refuses private networks on every redirect.
     *
     * @param string   $url     The document's URL
     * @param string[] $headers Request headers, as 'Name: value' lines
     * @return array The Webservice result
     */
    public static function fetchDocument(string $url, array $headers): array
    {
        return Webservice::safeSend('get', $url, null, $headers);
    }

    /**
     * Fetch the public key for a remote actor given a key ID.
     * The key ID is typically in the format "actorUri#main-key".
     *
     * @param string    $keyId  The public key ID from the Signature header
     * @param User|null $asUser Optional local user whose key signs the request
     * @return string|false PEM-encoded public key, or false on failure
     */
    public static function fetchPublicKey(string $keyId, ?User $asUser = null)
    {
        // Strip the fragment to get the actor URI
        $actorUri = preg_replace('/#.*$/', '', $keyId);

        $actorData = self::fetch($actorUri, $asUser);
        if (!$actorData || empty($actorData['publicKey'])) {
            return false;
        }

        $publicKey = $actorData['publicKey'];

        // Verify the key ID matches
        if (!empty($publicKey['id']) && $publicKey['id'] !== $keyId) {
            // Key ID mismatch - the actor may have rotated keys.
            // Still return the key if the owner matches.
            if (empty($publicKey['owner']) || $publicKey['owner'] !== $actorUri) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Key owner mismatch for ' . LogText::clean($keyId));
                return false;
            }
        }

        return $publicKey['publicKeyPem'] ?? false;
    }

    /**
     * Get any local user with a keypair for signing outbound requests.
     *
     * @return User|null
     */
    private static function getSigningUser(): ?User
    {
        // Prefer the currently logged-in user
        if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
            return \Idno\Core\Idno::site()->session()->currentUser();
        }

        // Fall back to the newest account that is not being deleted and has keys: the actor of a closed account answers 410, so a server could not get the
        // key a fetch signed with it names. (Closed accounts are few; a page of the newest is enough to find an open one.)
        $users = User::get([], [], 50);
        if (!empty($users) && is_array($users)) {
            foreach ($users as $user) {
                // Ensure the user has a keypair (generates one if needed)
                if ($user instanceof User && !$user->isClosed() && $user->getPrivateKey()) {
                    return $user;
                }
            }
        }

        return null;
    }
}
