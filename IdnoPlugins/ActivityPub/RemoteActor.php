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
     * A document is an actor's only at the actor's own address: its `id` must be the address
     * that was asked for, or the address the request ended at after redirects. A document
     * that names any other address is refused, whoever serves it. Addresses are compared as
     * they are written, without their fragment, and nothing else is set aside: a trailing
     * slash is part of an address, so `https://example.com/users/a` and
     * `https://example.com/users/a/` are two actors.
     *
     * @param string    $actorUri The remote actor's ID URI
     * @param User|null $asUser   Optional local user whose key signs the request
     * @return array|false Structured actor data, or false on failure
     */
    public static function fetch(string $actorUri, ?User $asUser = null)
    {
        $document = self::fetchJson($actorUri, $asUser);
        if (!$document) {
            return false;
        }

        if (!self::isDocumentOf($document, $actorUri)) {
            \Idno\Core\Idno::site()->logging()->warning(
                'ActivityPub: The document at ' . LogText::clean($actorUri) . ' names another actor, ' . LogText::clean($document['data']['id'])
            );
            return false;
        }

        return self::describe($document['data']);
    }

    /**
     * Whether two addresses are the same, leaving out the fragment of each.
     *
     * @param mixed $one   An address; anything but a non-empty string is never the same as another address
     * @param mixed $other The address to compare it with
     * @return bool True when both are non-empty and equal once their fragments are left out
     */
    public static function isSameAddress($one, $other): bool
    {
        if (!is_string($one) || !is_string($other) || $one === '' || $other === '') {
            return false;
        }

        return self::withoutFragment($one) === self::withoutFragment($other);
    }

    /**
     * The address with its `#fragment`, if any, cut off.
     */
    private static function withoutFragment(string $address): string
    {
        return (string) preg_replace('/#.*$/s', '', $address);
    }

    /**
     * Whether a fetched document is the one that belongs at the address it was asked for at
     *
     * @param array  $document What fetchJson() returned
     * @param string $address  The address that was asked for
     * @return bool True when the document's id is the address asked for, or the address the request ended at
     */
    private static function isDocumentOf(array $document, string $address): bool
    {
        return self::isSameAddress($document['data']['id'], $address)
            || self::isSameAddress($document['data']['id'], $document['address']);
    }

    /**
     * Fetch the ActivityPub document at an address, whatever it says it is.
     *
     * @param string    $uri    The address
     * @param User|null $asUser Optional local user whose key signs the request
     * @return array|false 'data' (the document, which has an `id` that is a text) and 'address'
     *                     (where the request ended after redirects), or false on failure
     */
    private static function fetchJson(string $uri, ?User $asUser = null)
    {
        if ($uri === '' || !filter_var($uri, FILTER_VALIDATE_URL)) {
            \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid actor URI: ' . LogText::clean($uri));
            return false;
        }

        // SSRF protection: block requests to private/reserved IP ranges
        if (!\Idno\Core\UrlValidator::isSafeUrl($uri)) {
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
                $signedHeaders = HTTPSignature::signGet($asUser->getPrivateKey(), $keyId, $uri);
                // signGet includes its own Accept header; replace it with our more comprehensive one
                $signedHeaders = array_filter($signedHeaders, function ($h) {
                    return stripos($h, 'Accept:') !== 0;
                });
                $headers = array_merge($signedHeaders, $headers);
            }

            $response = self::fetchDocument($uri, $headers);

            if (empty($response['content']) || $response['response'] < 200 || $response['response'] >= 300) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Failed to fetch actor ' . LogText::clean($uri) . ' (HTTP ' . (int) ($response['response'] ?? 0) . ')');
                return false;
            }

            $data = json_decode($response['content'], true);
            if (!is_array($data) || empty($data['id']) || !is_string($data['id'])) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Invalid actor document from ' . LogText::clean($uri));
                return false;
            }

            $address = $response['effective_url'] ?? '';

            return ['data' => $data, 'address' => is_string($address) && $address !== '' ? $address : $uri];

        } catch (\Exception $e) {
            \Idno\Core\Idno::site()->logging()->error('ActivityPub: Exception fetching actor ' . LogText::clean($uri) . ': ' . LogText::clean($e->getMessage()));
            return false;
        }
    }

    /**
     * The parts of an actor document that the plugin uses
     *
     * @param array $data The document
     * @return array The actor's `id`, `inbox`, `sharedInbox`, `outbox`, `preferredUsername`, `name`, `handle` (name@host), `icon` (an address), `summary`,
     *               `url`, `publicKey`, `followers` and `following`, each null when the document lacks it
     */
    private static function describe(array $data): array
    {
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
     * Fetch a key by its ID, and say which actor it belongs to.
     *
     * The key ID is fetched without its fragment. Most servers name a key
     * "actorUri#main-key", so that is the actor's own document, and the key in it is the
     * actor's. Some give a key an address of its own (GoToSocial: actorUri/main-key), or name
     * it with a slash the actor's address lacks (BookWyrm: actorUri/#main-key), and the document
     * there names the actor. What such a document says is not taken on trust: the actor it names
     * is fetched at its own address, and must publish a key with exactly this ID. Either way
     * the key that is returned was read from the document at the actor's own address.
     *
     * @param string    $keyId  The public key ID from the Signature header
     * @param User|null $asUser Optional local user whose key signs the request
     * @return array|false 'actor' (the `id` of the actor that publishes the key), 'publicKeyPem'
     *                     and 'document' (that actor's document, as fetch() describes it), or false
     */
    public static function fetchKey(string $keyId, ?User $asUser = null)
    {
        $address = self::withoutFragment($keyId);

        $document = self::fetchJson($address, $asUser);
        if (!$document) {
            return false;
        }
        $data = $document['data'];

        if (self::isDocumentOf($document, $address) && !empty($data['publicKey'])) {
            // The actor's own document
            $actorData = self::describe($data);
            $publicKey = $data['publicKey'];

            // The actor may have rotated keys: a key with another ID is still the actor's
            // if the document says the actor owns it.
            if (is_array($publicKey) && !empty($publicKey['id']) && $publicKey['id'] !== $keyId
                && (empty($publicKey['owner']) || $publicKey['owner'] !== $actorData['id'])
            ) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Key owner mismatch for ' . LogText::clean($keyId));
                return false;
            }
        } else {
            // The key has an address of its own. Ask the actor it names.
            $owner = empty($data['publicKey']) && !empty($data['owner']) ? $data['owner'] : $data['id'];
            if (!is_string($owner) || self::isSameAddress($owner, $address)) {
                return false;
            }
            $actorData = self::fetch($owner, $asUser);
            if (!$actorData) {
                return false;
            }
            $publicKey = $actorData['publicKey'];
            if (!is_array($publicKey) || ($publicKey['id'] ?? null) !== $keyId) {
                \Idno\Core\Idno::site()->logging()->warning(
                    'ActivityPub: ' . LogText::clean($actorData['id']) . ' does not publish the key ' . LogText::clean($keyId)
                );
                return false;
            }
        }

        if (!is_array($publicKey) || empty($publicKey['publicKeyPem']) || !is_string($publicKey['publicKeyPem'])) {
            return false;
        }

        return ['actor' => $actorData['id'], 'publicKeyPem' => $publicKey['publicKeyPem'], 'document' => $actorData];
    }

    /**
     * Get a local user whose key signs outbound requests that are made for the site: never one who is banned, or whose account is closed.
     *
     * @return User|null The logged-in member if there is one, else the newest member with a key; null when no member can sign
     */
    private static function getSigningUser(): ?User
    {
        // Prefer the currently logged-in user
        if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
            return \Idno\Core\Idno::site()->session()->currentUser();
        }

        // Fall back to the newest member who has an actor and keys: the actor of a closed account answers 410, so a server could not get the
        // key a fetch signed with it names, and a banned member must not speak for the site. Every page of members is looked through, as many accounts as there are may be closed or banned.
        $offset = 0;
        while ($users = User::get([], [], 50, $offset)) {
            if (!is_array($users)) {
                break;
            }
            foreach ($users as $user) {
                if (!($user instanceof User) || $user->isBanned() || $user->isClosed()) {
                    continue;
                }
                // Ensure the user has a keypair (generates one if needed)
                if ($user->getPrivateKey()) {
                    return $user;
                }
            }
            $offset += 50;
        }

        return null;
    }
}
