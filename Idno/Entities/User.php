<?php

    /**
     * A member of the site: their account, profile, sign-in details and the settings that belong to them.
     *
     * A user is an Entity, so it is saved, found and read like any other record, and its own record id is what
     * other records store as their owner, their access setting or an access group member. A user is its own
     * owner and is always public. Its address is `profile/<handle>` on the site, and its ActivityPub actor
     * address is `actor/<handle>`.
     *
     *     $user = \Idno\Entities\User::getByHandle('alice');
     *     if ($user && $user->checkPassword($typedPassword)) {
     *         echo $user->getURL();   // https://example.com/profile/alice
     *     }
     *
     * Passwords are never stored: setPassword() keeps a hash, checkPassword() compares against it. A
     * member can be banned (see ban()), and an account can be closed while it is being deleted
     * (see isClosed()); neither can sign in. Administrators have the `admin` flag, and the admin check
     * answers no for a request made with an API key.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    use Idno\Common\Entity;
    use Idno\Core\Email;

    /**
     * A member of the site, with their profile, sign-in details and settings, stored as an entity.
     */
    #[\Idno\Storage\Attribute\AsEntity('user')]
    #[\Idno\Storage\Attribute\IndexedField('handle')]
    #[\Idno\Storage\Attribute\IndexedField('email')]
    class User extends \Idno\Common\Entity
        implements \Idno\Common\JSONLDSerialisable
    {

        /**
         * Whether this object changed the password's hash (setPassword(), setPasswordHash(), the upgrade of a hash in checkPassword())
         * since it was loaded or last saved: only then does a save write the hash. Not stored (a PHP property, not an attribute).
         *
         * @var bool
         */
        private $passwordHashChanged = false;

        /**
         * Whether this object changed the password itself (setPassword()), and so the marker that the user's sessions are
         * bound to: only then does a save write the marker.
         *
         * @var bool
         */
        private $passwordMarkerChanged = false;

        /**
         * Builds an empty user. Unlike other entities, a user has no owner, even when someone is signed in.
         */
        function __construct()
        {

            parent::__construct();
            $this->owner = false;

        }

        /**
         * Registers the listeners users need: the WebFinger links for a member, the removal of a closed account
         * and the clean-up of follow lists that the queue's worker runs, and the refresh of the session when
         * the signed-in member is saved. It runs once when the site starts.
         */
        static function registerEvents()
        {

            // Hook to add user data to webfinger
            \Idno\Core\Idno::site()->events()->addListener(
                'webfinger', function (\Idno\Core\Event $event) {

                    $eventdata = $event->data();
                    $user      = $eventdata['object'];

                    $links = $event->response();
                    if (empty($links)) {
                        $links = array();
                    }

                    if ($user instanceof User) {
                        $links = [
                        [
                          'rel' => 'self',
                          'type' => 'application/activity+json',
                          'href' => $user->getActivityPubActorID()
                        ],
                        [
                          'rel'  => 'http://webfinger.net/rel/profile-page',
                          'type' => 'text/html',
                          'href' => $user->getURL()
                        ]
                        ];

                        $iconUrl = $user->getIcon();
                        $iconMime = parent::getMediaMimeType($iconUrl);
                        if ($iconUrl && $iconMime) {
                            $links[] = [
                              'rel'  => 'http://webfinger.net/rel/avatar',
                              'type' => $iconMime,
                              'href' => $iconUrl
                            ];
                        }
                    }

                    $event->setResponse($links);

                }
            );

            // The removal of a closed account's content and of the account, run by the worker (User::delete() with the asynchronous queue)
            \Idno\Core\Idno::site()->events()->addListener(
                self::REMOVE_EVENT, function (\Idno\Core\Event $event) {
                    $data = $event->data();
                    // The account is named by its record id
                    $id   = $data['account_id'] ?? null;
                    $user = false;
                    if (is_string($id) && $id !== '') {
                        $found = User::getByID($id);
                        $user  = $found instanceof User ? $found : false;
                    }
                    if (!$user instanceof User || !$user->isClosed()) {
                        return; // gone already, or never closed: a message for the account of nobody, or of an account that is in use, deletes nothing
                    }
                    $outcome = $user->removeAccount(self::CONTENT_BATCH, self::removalSeconds());
                    if ($outcome === 'time') {
                        \Idno\Core\Idno::site()->queue()->enqueue('default', self::REMOVE_EVENT, ['account_id' => (string) $user->getID()], false);
                    } else if ($outcome === 'refused') {
                        \Idno\Core\Idno::site()->logging()->warning('The removal of an account stopped: nothing more could be removed (a record was refused or could not be read; the log says which). Deleting the account again on the Users page carries on.');
                    }
                }
            );

            // The clean-up of other members' follow lists after an account is gone (User::forgetFromFollowLists()): pages by place, a page that fails
            // raises, so the queue tries it again, and a long one goes on as a new event from where it got to
            \Idno\Core\Idno::site()->events()->addListener(
                self::FORGET_EVENT, function (\Idno\Core\Event $event) {
                    $data   = $event->data();
                    $id     = $data['account_id'] ?? null;
                    $after  = $data['after'] ?? null;
                    if (!is_string($id) || $id === '') {
                        return;
                    }
                    if (\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', $id) !== null) {
                        return; // the account is still there: a stray or repeated message changes no one's list
                    }
                    if ($after !== null && !(is_array($after) && is_int($after['created'] ?? null) && is_string($after['id'] ?? null))) {
                        $after = null; // (a cursor that is none starts again: every step is safe to repeat)
                    }
                    $next = self::forgetFromFollowLists($id, self::CONTENT_BATCH, self::removalSeconds() ?? 20.0, $after);
                    if ($next !== null) {
                        \Idno\Core\Idno::site()->queue()->enqueue('default', self::FORGET_EVENT, ['account_id' => $id, 'after' => $next], false);
                    }
                }
            );

            // Refresh session user whenever it is saved
            \Idno\Core\Idno::site()->events()->addListener(
                'saved', function (\Idno\Core\Event $event) {

                    $eventdata = $event->data();
                    $user      = $eventdata['object'];

                    if ($user instanceof User) {
                        if ($currentUser = \Idno\Core\Idno::site()->session()->currentUser()) {
                            if ($user->getID() == $currentUser->getID()) {
                                \Idno\Core\Idno::site()->session()->refreshSessionUser($user);
                            }
                        }
                    }

                }
            );

        }

        /**
         * Retrieve the URI to this user's avatar icon image: one a plugin supplies through the `icon` event, the
         * member's stored picture, or else a default drawn from the member's name
         * (if none has been saved, a default is returned)
         *
         * @return string The address of the avatar image
         */
        function getIcon()
        {
            $response = \Idno\Core\Idno::site()->events()->triggerEvent('icon', array('object' => $this));
            if (!empty($response) && $response !== true) {
                return $response;
            }
            if (!empty($this->image)) {
                return $this->image;
            }
            if (!empty($this->icon)) {
                return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'file/' . $this->icon;
            }

            return \Idno\Core\Idno::site()->template()->__(array('user' => $this))->draw('entity/User/icon');
        }

        /**
         * Retrieve the avatar as an ActivityPub `Image` object: `url`, `type` and `mediaType`
         * (`mediaType` is false when the picture is not a file this site stores)
         *
         * @return array{url: string, type: string, mediaType: string|false} The avatar as an ActivityPub `Image` object
         */
        function getIconObject()
        {
            return [
                'url' => $this->getIcon(),
                'type' => 'Image',
                'mediaType' => parent::getMediaMimeType($this->getIcon()),
            ];
        }

        /**
         * Return the user's current timezone.
         *
         * @return string|null A timezone name such as `America/Los_Angeles`; null when the member has not set one
         */
        function getTimezone()
        {
            return $this->timezone;
        }

        /**
         * A friendly alias for getTitle.
         *
         * @return string The member's name (the entity title)
         */
        function getName()
        {
            return $this->getTitle();
        }

        /**
         * A friendly alias for setTitle().
         *
         * @param string $name The name to show for the member
         * @return null Always null: setTitle() returns nothing
         */
        function setName($name)
        {
            return $this->setTitle($name);
        }

        /**
         * Get the profile URL for this user: the address stored for a remote member, otherwise
         * `profile/<handle>` on this site
         *
         * @return string The address of the member's profile page
         */
        function getURL()
        {
            if (!empty($this->url)) {
                return $this->url;
            }

            return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'profile/' . $this->getHandle();
        }

        /**
         * Get the ActivityPub actor ID for this user: `actor/<handle>` on this site, even when the profile
         * address is something else
         *
         * @return string The address of the member's ActivityPub actor
         */
        function getActivityPubActorID()
        {
            // Always use the canonical actor path, never the user's profile URL.
            // The actor URL must match the route registered by the ActivityPub plugin.
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'actor/' . $this->getHandle();
        }

        /**
         * Get the IndieAuth identity URL for this user: the site's home address on a single-user site,
         * otherwise the member's profile address
         *
         * @return string The address that identifies the member to IndieAuth
         */
        function getIndieAuthURL()
        {
            if (\Idno\Core\Idno::site()->config()->single_user) {
                return \Idno\Core\Idno::site()->config()->getDisplayURL();
            }

            return $this->getURL();
        }

        /**
         * Wrapper for getURL for consistency
         *
         * @return string The address of the member's profile page, the same as getURL()
         */
        function getDisplayURL()
        {
            return $this->getURL();
        }

        /**
         * Retrieves this user's handle, the short lower-case name in their profile address
         *
         * @return string|null Null for a user who has none yet
         */

        function getHandle()
        {
            return $this->handle;
        }

        /**
         * The ActivityPub `endpoints` object for this user: the site's shared inbox
         *
         * @return array{sharedInbox: string} The address of the site's shared inbox
         */

        function getActivityPubEndpoints()
        {
            return [ 'sharedInbox' => \Idno\Core\Idno::site()->config()->getDisplayURL() . 'inbox'];
        }

        /**
         * Get the ActivityPub followers collection URL for this user
         *
         * @return string The address of the member's ActivityPub followers collection
         */
        function getActivityPubFollowersURL()
        {
            return $this->getActivityPubActorID() . '/followers';
        }

        /**
         * Retrieves user by email address
         *
         * @param  string $email The address to look for, as it is stored
         * @return User|false False when the address is empty or no one has it
         */
        static function getByEmail($email)
        {
            if (!is_string($email) || $email === '') {
                return false;
            }
            if ($result = \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), array('email' => $email), null, 1)) {
                foreach ($result as $row) {
                    return $row;
                }
            }

            return false;
        }

        /**
         * A user is its own owner.
         *
         * @return static The member itself
         */
        function getOwner()
        {
            return $this;
        }

        /**
         * A user is its own owner, so this is its own record id.
         *
         * @return string|null Null for a user that has not been saved
         */
        function getOwnerID()
        {
            return $this->getID();
        }

        /**
         * Retrieve a text description of this user: the description from their profile
         *
         * @return string Empty when they have not written one
         */
        function getDescription()
        {
            if (!empty($this->profile['description'])) {
                return $this->profile['description'];
            }

            return '';
        }

        /**
         * Retrieve a one-line text description of this user: their tagline, else the short description, else the
         * profile description, with markup removed and cut to $words words (` ...` is added when it was cut)
         *
         * @param  int $words The most words to keep
         * @return string Empty when the member has no tagline or description
         */
        function getShortDescription($words = 25)
        {
            if (!empty($this->profile['tagline'])) {
                $tagline = $this->profile['tagline'];
            } else if (!empty($this->short_description)) {
                $tagline = $this->short_description;
            } else {
                $tagline = $this->getDescription();
            }

            if (!empty($tagline)) {
                $description       = strip_tags($tagline);
                $description_words = explode(' ', $description);
                $description       = implode(' ', array_slice($description_words, 0, $words));
                if (count($description_words) > $words) {
                    $description .= ' ...';
                }

                return $description;
            }

            return '';
        }

        /**
         * Sets this user's username handle: lower-cased, letters and digits only. A handle that is empty,
         * has other characters, is in use, or is reserved by the site is not set.
         *
         * @param  string $handle The handle to set, as typed
         * @return bool Always false, whether or not the handle was set: check getHandle() to see whether it took
         */

        function setHandle($handle)
        {
            $handle = trim($handle);
            $handle = strtolower($handle);
            if (!empty($handle) && ctype_alnum($handle)) {
                if (!self::getByHandle($handle) && !\Idno\Core\AccountRegistry::handleIsReserved($handle)) {
                    $this->handle = $handle;
                }
            }

            return false;
        }

        /**
         * Retrieves user by handle
         *
         * @param  string $handle The handle to look for, as stored (lower case)
         * @return User|false False when the handle is empty or no one has it
         */
        static function getByHandle($handle)
        {
            if (!is_string($handle) || $handle === '') {
                return false;
            }
            if ($result = \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), array('handle' => $handle), null, 1)) {
                foreach ($result as $row) {
                    return $row;
                }
            }

            return false;
        }

        /**
         * Retrieve a user by their profile URL: the address stored for a remote member, or a profile, actor or
         * public-id address of this site that names a local member.
         *
         * @param  string $url The profile address to look for
         * @return User|false False when the address is empty, another site's and not a stored one, or names no member
         */
        static function getByProfileURL($url)
        {
            if (!is_string($url) || $url === '') {
                return false;
            }
            // If user explicitly has a profile url set (generally this means it's a RemoteUser class
            if ($result = \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), array('url' => $url), null, 1)) {
                foreach ($result as $row) {
                    return $row;
                }
            }
            // Ok, now try and see if we can get the local profile: the member whose profile address (or actor address, or published id) it is
            $resolver = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class);
            $named = $resolver->isLocalAddress($url) ? $resolver->resolve($url) : null; // another site's address costs no lookup
            if ($named !== null && $named->kind === \Idno\Identity\ResolvedRecord::ENTITY) {
                $user = \Idno\Common\Entity::getByID($named->id);
                if ($user instanceof \Idno\Entities\User && !($user instanceof \Idno\Entities\RemoteUser)) {
                    return $user;
                }
            }

            // Can't find
            return false;
        }

        /**
         * Returns this user's unique key for use with the API, and generates a new one (and saves it) if they
         * don't have one yet
         *
         * @return string Empty for a closed account, which has none and is not given one
         */
        function getAPIkey()
        {
            if ($this->isClosed()) {
                return ''; // a closed account has no key, and none is made for it
            }
            if (!empty($this->apikey)) {
                return $this->apikey;
            }

            return $this->generateAPIkey();
        }

        /**
         * Generate a new random API key for this user, save it, and return it. The old key stops working.
         *
         * @return string The new key
         */
        function generateAPIkey()
        {
            $token = new \Idno\Core\TokenProvider();

            $apikey       = strtolower(base64_encode($token->generateToken(24)));
            $this->apikey = $apikey;
            $this->save();

            return $apikey;
        }

        /**
         * Returns this user's public key as the `publicKey` part of an ActivityPub actor: `id`, `owner` and
         * `publicKeyPem`. A key pair is made first if the member has none.
         *
         * @return array{id: string, owner: string, publicKeyPem: string} The key's id, the actor that owns it and the public key in PEM form
         */
        function getPublicKey()
        {
            if (empty($this->publicKeyPem)) {
                $this->generateKeyPair();
            }

            $publicKey = [
                'id' => $this->getActivityPubActorID() . '#main-key',
                'owner' => $this->getActivityPubActorID(),
                'publicKeyPem' => $this->publicKeyPem,
            ];

            return $publicKey;
        }

        /**
         * Returns this user's PublicKeyPem for ActivityPub, and generates a new one if they don't
         * have one yet
         *
         * @return string The public key in PEM form
         */
        function getPublicKeyPem()
        {
            if (empty($this->publicKeyPem)) {
                $this->generateKeyPair();
            }

            return $this->publicKeyPem;
        }

        /**
         * Returns this user's PrivateKey for ActivityPub, and generates a new one if they don't
         * have one yet
         *
         * @return string The private key in PEM form
         */
        public function getPrivateKey()
        {
            if (empty($this->privateKey)) {
                $this->generateKeyPair();
            }

            return $this->privateKey;
        }

        /**
         * Generate a new RSA key pair for this user, which signs what the site sends as them over ActivityPub, and
         * save it. This replaces any pair the member has, so other servers that cached the old public key will
         * refuse their posts until they fetch the new one. Props to wordpress-activitypub.
         *
         * @return array|null Null when the key pair was made and saved; an array of two nulls, with nothing saved, when
         *                    the keys could not be made
         */
        function generateKeyPair()
        {
            $config = array(
                'digest_alg' => 'sha512',
                'private_key_bits' => 2048,
                'private_key_type' => \OPENSSL_KEYTYPE_RSA,
            );

            $key = \openssl_pkey_new($config);
            $priv_key = null;

            \openssl_pkey_export($key, $priv_key);

            $detail = \openssl_pkey_get_details($key);

            // check if keys are valid
            if (
                empty($priv_key) || ! is_string($priv_key) ||
                ! isset($detail['key']) || ! is_string($detail['key'])
            ) {
                return array(
                    'private_key' => null,
                    'public_key'  => null,
                );
            }

            $this->privateKey = $priv_key;
            $this->publicKeyPem = $detail['key'];
            $this->save(true);

            return;
        }

        /**
         * Is this user an admin? Always false for a request signed with an API key, whoever the member is.
         *
         * @return bool True when the member is an administrator and the request is not signed with an API key
         */
        function isAdmin()
        {
            if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {
                return false; // Refs #831 - limit admin access on API
            }
            if (!empty($this->admin)) {
                return true;
            }

            return false;
        }

        /**
         * Set this user's site administrator status. The change is kept in memory until the user is saved.
         *
         * @param bool $admin True to make the user an administrator, anything else to take that away
         */
        function setAdmin($admin)
        {
            if ($admin == true) {
                $this->admin = true;
            } else {
                $this->admin = false;
            }
        }

        /**
         * How many administrators the site has. The one place the count is made: administrators who cannot sign in
         * (an account that is being deleted, see isClosed(), or that is banned) are not counted.
         *
         * @return int The number of administrators who can sign in
         */
        static function countAdministrators()
        {
            $count = 0;
            foreach (static::get(['admin' => true], [], 10000) ?: [] as $user) {
                if (!empty($user->admin) && !$user->isClosed() && !$user->isBanned()) {
                    $count++;
                }
            }

            return $count;
        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) edit
         * this user? Everything Entity::canEdit() requires still applies; then a member can edit themselves, and
         * the `canEdit/user` event can allow anyone else.
         *
         * @param  string $user_id A member's record id; empty for the signed-in member
         * @return bool True when the signed-in or given member may edit this member
         */

        function canEdit($user_id = '')
        {

            if (!parent::canEdit($user_id)) {
                return false;
            }

            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }

            if ($this->refersTo($user_id)) {
                return true;
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent('canEdit/user', ['object' => $this, 'user_id' => $user_id], false);

        }

        /**
         * Retrieve the URL required to edit this user's profile
         *
         * @return string The address of the member's profile edit page
         */
        function getEditURL()
        {
            return \Idno\Core\Idno::site()->config()->url . 'profile/' . $this->getHandle() . '/edit';
        }

        /**
         * Sets the built-in password property to a safe hash (if the
         * password is acceptable). This counts as changing the password, so every session of this member that
         * is open stops being accepted once the user is saved. Nothing is saved here.
         *
         * @param  string $password The new password, as typed
         * @return bool False for an empty password, or one the hasher refuses (empty once trimmed, or too long)
         */
        function setPassword($password)
        {
            if (!empty($password)) {
                try {
                    $this->password = self::passwords()->hash((string)$password);
                    $this->passwordHashChanged = true;
                    // A real change of the password: the marker that the sessions of the user are bound to
                    // (see Session::passwordFingerprint()). The replacement of a hash of the same password by a new one
                    // (checkPassword()) leaves it alone.
                    $this->password_generation = bin2hex(random_bytes(16));
                    $this->passwordMarkerChanged = true;
                } catch (\InvalidArgumentException $e) {
                    // Empty once trimmed, or longer than the hasher accepts
                    return false;
                }

                return true;
            }

            return false;
        }

        /**
         * Stores a ready-made hash of the user's password (an import, a migration): the password is not changed, so no marker
         * is written and no session of the user ends. A save writes it, as it writes the hash setPassword() makes.
         *
         * @param  string $hash A hash made by the same scheme as setPassword() (see Passwords)
         * @return bool Always true
         */
        function setPasswordHash($hash)
        {
            $this->password = (string)$hash;
            $this->passwordHashChanged = true;

            return true;
        }

        /**
         * Whether this object has changed the user's password and not yet saved it: a save of it is the change of the password
         * (the session that makes it takes the new fingerprint).
         *
         * @return bool True when the password was changed on this object and not yet saved
         */
        function hasUnsavedPasswordChange()
        {
            return $this->passwordMarkerChanged;
        }

        /**
         * Verifies that the supplied password matches this user's password. A hash that is not as
         * a new one would be (another cost, or one PHP made by cutting a long password) is replaced
         * by a new one, and saved, when the password is right; a failure to store it never fails the check.
         *
         * @param  string $password The password as typed
         * @return bool False for an empty password or a wrong one
         */
        function checkPassword($password)
        {
            if (empty(trim($password))) {
                return false;
            }
            $current = (string)$this->password;
            $result  = self::passwords()->verifyAndRehash($current, (string)$password);
            if ($result === null) {
                return false;
            }
            if ($result !== $current) {
                try {
                    $this->password = $result;
                    $this->passwordHashChanged = true;
                    $this->save(true);
                } catch (\Throwable $e) {
                    \error_log('Idno: could not store a password hash that was upgraded: ' . get_class($e));
                }
            }

            return true;
        }

        /**
         * The password service: the container's, or one built directly where there is no container
         *
         * @return \Idno\Security\Passwords The password service
         */
        private static function passwords()
        {
            try {
                return \Idno\Core\Idno::container()->get(\Idno\Security\Passwords::class);
            } catch (\Throwable $e) {
                return new \Idno\Security\Passwords();
            }
        }

        /**
         * Check that a new password is strong enough to accept. The default rule is at least `Passwords::MIN_LENGTH` characters;
         * a listener of `user/password/checkstrength` can change the answer. A password longer than the hasher
         * can store is always refused.
         *
         * @param  string $password The new password, as typed
         * @return bool True when the password is accepted
         */
        static function checkNewPasswordStrength($password)
        {

            $default = false;

            // Default "base" password validation
            if (strlen($password) >= \Idno\Security\Passwords::MIN_LENGTH) {
                $default = true;
            }

            // One the hasher cannot store is no password at all, whatever a listener says: it would be reported as changed and never saved
            if (strlen((string) $password) > \Idno\Security\Passwords::MAX_BYTES) {
                return false;
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent(
                'user/password/checkstrength', array(
                'password' => $password
                ), $default
            );

        }

        /**
         * What the site keeps of the current password recovery code - if it's less than three hours old
         *
         * This is the SHA-256 of the code (see hashPasswordRecoveryCode()), never the code that was mailed: a copy of the database must not hold a link
         * that resets a password. Ask passwordRecoveryCodeMatches() whether a code is the right one.
         *
         * @return string|false False when there is no code or it is more than three hours old
         */
        function getPasswordRecoveryCode()
        {
            if ($code = $this->password_recovery_code) {
                if ($this->password_recovery_code_time > (time() - (3600 * 3))) {
                    return $code;
                }
            }

            return false;
        }

        /**
         * What is stored of a recovery code. The code is 128 random bits, so a fast hash is as strong as a slow one would be.
         *
         * @param  string $code The recovery code that was mailed
         * @return string The SHA-256 hash of the code, in hex
         */
        static function hashPasswordRecoveryCode($code)
        {
            return hash('sha256', (string)$code);
        }

        /**
         * Is this the user's current recovery code (made less than three hours ago, and not used)?
         *
         * @param  mixed $code What was typed or sent
         * @return bool True when the code is the member's current recovery code; false for anything else
         */
        function passwordRecoveryCodeMatches($code)
        {
            if (!is_string($code) || $code === '') {
                return false;
            }
            $stored = $this->getPasswordRecoveryCode();

            return is_string($stored) && hash_equals($stored, static::hashPasswordRecoveryCode($code));
        }

        /**
         * Add a password recovery code to the user, replacing any earlier one. It is good for three hours. The
         * user is not saved.
         *
         * @return string The new recovery code, suitable for sending in an email (only its hash is stored)
         */
        function addPasswordRecoveryCode()
        {
            $token = new \Idno\Core\TokenProvider();

            $auth_code                         = bin2hex($token->generateToken(16));
            $this->password_recovery_code      = static::hashPasswordRecoveryCode($auth_code);
            $this->password_recovery_code_time = time();

            return $auth_code;
        }

        /**
         * Clears this user's password recovery code (eg if they log in and don't need it anymore).
         * The user is not saved.
         */
        function clearPasswordRecoveryCode()
        {
            $this->password_recovery_code = false;
        }

        /**
         * Does this user have everything they need to be a fully-fledged
         * Idno member? This method checks that a handle and a name are filled in.
         *
         * @return bool True when the member has both a handle and a name
         */

        function isComplete()
        {
            $handle = $this->getHandle();
            $title  = $this->getTitle();
            if (!empty($handle) && !empty($title)) {
                return true;
            }

            return false;
        }

        /**
         * Count the number of posts this user has made, across all the registered content types
         *
         * @return int The number of posts the member owns
         */
        function countPosts()
        {
            $types = \Idno\Common\ContentType::getRegisteredClasses();
            return \Idno\Common\Entity::countFromX($types, array('owner' => $this->getID()));
        }

        /**
         * Marks a user as being followed by this user, adds them to this user's "People I follow..."
         * access group, and fires the `follow` event. Remember to save this user entity.
         *
         * @param  \Idno\Entities\User $user The member to follow; anything else, such as an id, follows no one
         * @return bool False when the argument is not a user or is already followed
         */
        function addFollowing($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                if (!$this->isFollowing($user)) {
                    // A person is followed under their record id
                    $users                          = $this->getFollowingArray();
                    $users[(string) $user->getID()] = array('name' => $user->getTitle(), 'icon' => $user->getIcon(), 'url' => $user->getURL());
                    $this->following                = $users;

                    // Create/modify ACL for following user
                    $acl = \Idno\Entities\AccessGroup::getOne(
                        array(
                        'owner'             => $this->getID(),
                        'access_group_type' => 'FOLLOWING'
                        )
                    );

                    if (empty($acl)) {
                        $acl                    = new \Idno\Entities\AccessGroup();
                        $acl->title             = "People I follow...";
                        $acl->access_group_type = 'FOLLOWING';
                    }

                    $acl->addMember($user->getID());
                    $acl->save(true);

                    \Idno\Core\Idno::site()->events()->triggerEvent('follow', array('user' => $this, 'following' => $user));

                    return true;
                }
            }

            return false;
        }

        /**
         * Get a list of the record ids of the people this user marks as following (one whose record is gone is left out)
         *
         * @return string[] The record ids of the people followed; empty when none
         */
        function getFollowingIDs()
        {
            $ids = [];
            foreach (array_keys($this->getFollowingArray()) as $key) {
                $key = (string) $key;
                if ($key === '') {
                    continue;
                }
                if (!is_array(\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', $key))) {
                    // (a person whose record is gone is no one to follow)
                    $key = '';
                }
                if ($key !== '' && !in_array($key, $ids, true)) {
                    $ids[] = $key;
                }
            }

            return $ids;
        }

        /// Whether the deprecation line of getFollowingUUIDs() was logged in this process
        private static $followingDeprecationLogged = false;

        /**
         * Get a list of the public ids of the users that this user marks as following
         *
         * @deprecated Use getFollowingIDs(): the people followed are named by their record ids.
         * @return string[] The public ids of the people followed; empty when none
         */
        function getFollowingUUIDs()
        {
            if (!self::$followingDeprecationLogged) {
                self::$followingDeprecationLogged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: User::getFollowingUUIDs() is deprecated; use User::getFollowingIDs(), which gives record ids.');
            }
            $uuids = [];
            foreach (array_keys($this->getFollowingArray()) as $key) {
                $key = (string) $key;
                if ($key !== '' && !str_contains($key, '/')) {
                    $record = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', $key);
                    $key    = is_array($record) && is_string($record['uuid'] ?? null) ? $record['uuid'] : '';
                }
                if ($key !== '' && !in_array($key, $uuids, true)) {
                    $uuids[] = $key;
                }
            }

            return $uuids;
        }

        /**
         * Returns a list of users that this user marks as following, where the record id is the array key, and
         * the array is of the form ['name' => 'Name', 'url' => 'Profile URL', 'icon' => 'Icon URI']
         *
         * @return array Empty when this user follows no one
         */
        function getFollowingArray()
        {
            if (empty($this->following) || !is_array($this->following)) {
                return array();
            }
            // A 1.x list holds the people it added first as VALUES under number keys, `[0 => id, id => details]`; the upgrade keeps that shape with ids. Read it as
            // `[id => details]` (a value that is no record id, such as an address, is no one); the next save writes the keyed shape
            $people = array();
            foreach ($this->following as $key => $item) {
                if (!is_int($key) || is_array($item)) {
                    // (a key PHP made a number, a record id of plain digits, still holds details)
                    $people[$key] = $item;
                } elseif (is_string($item) && $item !== '' && !str_contains($item, '/')) {
                    if (!array_key_exists($item, $this->following)) {
                        $people[$item] = array();
                    }
                } else {
                    // an entry that is still a reference nobody converted: it follows no one, and is kept as it was
                    $people[$key] = $item;
                }
            }

            return $people;
        }

        /**
         * Removes a user from this user's followed list and from their "People I follow..." access group, and
         * fires the `unfollow` event. Remember to save this user entity.
         *
         * @param  \Idno\Entities\User $user The member to stop following
         * @return bool False when the argument is not a user (an id is not accepted)
         */
        function removeFollowing($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                $users = $this->getFollowingArray();
                unset($users[(string) $user->getID()]);
                $this->following = $users;

                $acl = \Idno\Entities\AccessGroup::getOne(
                    array(
                    'owner'             => $this->getID(),
                    'access_group_type' => 'FOLLOWING'
                    )
                );

                if (!empty($acl)) {
                    $acl->removeMember($user->getID());
                    $acl->save(true);
                }

                \Idno\Core\Idno::site()->events()->triggerEvent('unfollow', array('user' => $this, 'following' => $user));

                return true;
            }

            return false;
        }

        /**
         * Is the given user following this user?
         *
         * @param  \Idno\Entities\User $user The member who may follow this one
         * @return bool True when the given member follows this one; false for anything that is not a member
         */
        function isFollowedBy($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                if ($user->isFollowing($this)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Does this user follow the given user?
         *
         * @param  \Idno\Entities\User $user Anything but a user answers false
         * @return bool True when this member follows the given member
         */
        function isFollowing($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                return array_key_exists((string) $user->getID(), $this->getFollowingArray());
            }

            return false;
        }

        /**
         * Array of access group IDs that this user can *read* entities
         * from: `PUBLIC`, `SITE`, their own record id, and every access group that lists them as a reader
         *
         * @return string[] The ids of the access groups the member can read from
         */

        function getReadAccessGroupIDs()
        {
            return $this->getXAccessGroupIDs('read');
        }

        /**
         * Get an array of access group IDs that this user has an arbitrary permission for. Plugins can change
         * the list through the `permission:<permission>:ids` event.
         *
         * @param  string $permission Permission type, such as `read` or `write`
         * @return string[] The ids of the access groups the member has the permission for, after the permission event has changed the list
         */
        function getXAccessGroupIDs($permission)
        {
            $return = array('PUBLIC', 'SITE', $this->getID());
            if ($groups = \Idno\Core\Idno::site()->db()->getRecords(
                array('_id' => true),
                array(
                    'entity_subtype'         => 'Idno\\Entities\\AccessGroup',
                    $permission => $this->getID()),
                PHP_INT_MAX,
                0
            )
            ) {
                foreach ($groups as $group) {
                    if (!empty($group['_id']) && is_string($group['_id'])) {
                        $return[] = $group['_id'];
                    }
                }
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent("permission:$permission:ids", ['user' => $this], $return);
        }

        /**
         * Array of access group IDs that this user can *write* entities
         * to: `PUBLIC`, `SITE`, their own record id, and every access group that lists them as a writer
         *
         * @return string[] The ids of the access groups the member can write to
         */

        function getWriteAccessGroupIDs()
        {
            return $this->getXAccessGroupIDs('write');
        }

        /**
         * Does this user have the given permission? These are named permissions that plugins grant, kept on
         * the member; they are not the same as being an administrator.
         *
         * @param string $permission The name of the permission
         * @return bool True when the permission is among those granted to the member
         */
        function hasPermission($permission)
        {
            $permissions = $this->permissions;
            if (empty($permissions)) {
                $permissions = [];
            }

            $key = array_search($permission, $permissions);

            if ($key!==false) {
                return true;
            }

            return false;
        }

        /**
         * Grant access to a specific permission, and save the user.
         *
         * @param string $permission The name of the permission to grant
         * @return string|false The result of the save: false when it was refused
         */
        function grantPermission($permission)
        {

            $permissions = $this->permissions;
            if (empty($permissions)) {
                $permissions = [];
            }

            $permissions[] = $permission;

            $this->permissions = array_unique($permissions);

            return $this->save();
        }

        /**
         * Revoke a given permission, and save the user. A permission the user does not have changes nothing, but the user is still saved.
         *
         * @param string $permission The name of the permission to take away
         * @return string|false The result of the save: false when it was refused
         */
        function revokePermission($permission)
        {
            $permissions = $this->permissions;
            if (empty($permissions)) {
                $permissions = [];
            }

            $key = array_search($permission, $permissions);
            if ($key !== false) {
                unset($permissions[$key]);
            }

            $this->permissions = array_unique($permissions);

            return $this->save();
        }

        /**
         * Users are activity streams objects of type "person".
         *
         * @return string|false False for a user that has not been saved
         */
        function getActivityStreamsObjectType()
        {
            if (!empty($this->getID())) {
                return 'person';
            }

            return false;
        }

        /**
         * Return the total size of all files owned by this user. It is not implemented and always answers 0.
         *
         * @return int The number of bytes of files the member owns (always 0)
         */
        function getFileUsage()
        {
            $bytes = 0;

            // Gather bytes

            return $bytes;
        }

        /**
         * Flag this user for "Restricted Processing" as defined under the GDPR
         *
         * @see   https://techblog.bozho.net/gdpr-practical-guide-developers/
         * @param bool $restrict True to flag the user, false to lift the flag
         */
        public function setRestrictedProcessing($restrict = true)
        {
            $this->restrictedProcessing = $restrict;
        }

        /**
         * Get the "Restricted processing" status of this user.
         *
         * @return bool True when the member is flagged for restricted processing
         */
        public function getRestrictedProcessing()
        {

            if (!empty($this->restrictedProcessing)) {
                return true;
            }

            return false;
        }

        /**
         * @deprecated Notifications have been removed. This method is a no-op for backward compatibility.
         * @param mixed $notification Ignored
         * @return bool Always true
         */
        public function notify($notification)
        {
            return true;
        }

        /**
         * @deprecated Notifications have been removed. Always returns 0.
         * @return int Always 0
         */
        public function countUnreadNotifications()
        {
            return 0;
        }

        /**
         * Saves what the profile form sent: the profile fields, the name and a new picture. A picture that
         * is too large or is not a JPEG, PNG or GIF is refused with an error message to the signed-in member, and
         * the rest is still saved.
         *
         * @return string|false False when the signed-in member may not edit this user; otherwise the result of the save
         */
        function saveDataFromInput()
        {

            if (!$this->canEdit()) {
                return false;
            }

            $profile = \Idno\Core\Idno::site()->currentPage()->getInput('profile');
            if (!empty($profile)) {
                $this->profile = $profile;
            }
            if ($name = \Idno\Core\Idno::site()->currentPage()->getInput('name')) {
                $this->setName($name);
            }
            $avatar = \Idno\Core\Idno::site()->currentPage()->uploads('avatar')[0] ?? null;
            if ($avatar !== null && !$avatar->received()) {
                // PHP refused the picture (too large, cut short): the rest of the profile is saved, and the member is told why the picture
                // did not change
                \Idno\Core\Idno::site()->session()->addErrorMessage(
                    \Idno\Core\Upload::messageFor($avatar->state, $avatar->name, $avatar->error) . ' ' . \Idno\Core\Idno::site()->language()->esc_('Your picture was not changed.')
                );
            } else if ($avatar !== null && !in_array($avatar->type, array('image/png', 'image/jpg', 'image/jpeg', 'image/gif'))) {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->esc_('Your picture was not changed: a profile picture can be JPEG, PNG or GIF.'));
            }
            if ($avatar !== null && $avatar->received()) {
                if (in_array($avatar->type, array('image/png', 'image/jpg', 'image/jpeg', 'image/gif'))) {
                    if (getimagesize($avatar->path)) {
                        if ($icon = \Idno\Entities\File::createThumbnailFromFile($avatar->path, $avatar->name, 300, true)) {
                            $this->icon = (string)$icon;
                        } else if ($icon = \Idno\Entities\File::createFromFile($avatar->path, $avatar->name)) {
                            $this->icon = (string)$icon;
                        }
                    }
                }
            }

            return $this->save();

        }

        /// ban() or unban() changed this object and it was not saved since: the only way a save writes the ban it holds over the stored one
        private $banChangedNotSaved = false;

        /**
         * Saves this user. Unlike other entities, it does not check canEdit() unless you pass false.
         *
         * A password hash, a password change marker, or a ban that this object did not itself change is
         * taken from the stored record, so a copy loaded before another request changed them cannot write the
         * old values back. Otherwise it is Entity::save().
         *
         * @param bool $overrideAccess True (the default) skips the check that the signed-in member may edit this user
         * @return string|false The record id, or false when nothing was saved
         */
        function save($overrideAccess = true)
        {
            // Entity::save() writes the whole document, so an object loaded before another request changed the password (an
            // profile or settings form) would write the OLD hash and marker back. The hash and the marker are written only
            // when THIS object changed them; otherwise an existing user takes both from the stored record, just before it is
            // written (one read for each save of a user, never for a request). A new user has no stored record.
            $stored = null;
            if (!empty($this->_id) && !($this->passwordHashChanged && $this->passwordMarkerChanged)) {
                $stored = \Idno\Core\Idno::site()->db()->getRecord($this->_id);
                if (is_array($stored)) {
                    if (!$this->passwordHashChanged) {
                        $this->password = $stored['password'] ?? null;
                    }
                    if (!$this->passwordMarkerChanged) {
                        $this->password_generation = $stored['password_generation'] ?? null;
                    }
                }
            }
            // The same for a ban: a copy of this member read before an administrator banned them must not lift the ban (nor give back the administrator
            // right it took) when it is saved. A stored ban wins unless ban() or unban() changed this object.
            if (!empty($this->_id) && !$this->banChangedNotSaved) {
                $stored = $stored ?? \Idno\Core\Idno::site()->db()->getRecord($this->_id);
                if (is_array($stored) && !empty($stored['banned'])) {
                    foreach (['banned', 'ban_reason', 'banned_by', 'ban_hides_profile'] as $field) {
                        $this->$field = $stored[$field] ?? null;
                    }
                    $this->admin = !empty($stored['admin']);
                }
            }
            $result = parent::save($overrideAccess);
            if ($result) {
                $this->banChangedNotSaved    = false;
                $this->passwordHashChanged   = false;
                $this->passwordMarkerChanged = false;
            }

            return $result;
        }

        /// How many of an account's entities are looked up and deleted at a time
        const CONTENT_BATCH = 100;

        /// The event the worker runs to remove a closed account: its data is the `account_id`
        const REMOVE_EVENT = 'account/remove';

        /// The event that takes a removed account out of other members' lists of the people they follow
        const FORGET_EVENT = 'account/forget';

        /// The collections whose records an account owns (the site's own `site` collection is the site's, not a member's)
        const CONTENT_COLLECTIONS = ['entities', 'reader'];

        /**
         * Whether this account is closed: it is being deleted, or the deletion stopped before it was done. THE one question that decides whether an account
         * may sign in or act: a closed account cannot log on (a password, a session, a signed request, a bearer token, a queued event run as it), has no
         * API key, and its profile and posts answer as missing to everyone but an administrator. It is the first stored step of delete(), made before
         * anything is removed.
         *
         * @return bool True when the account is closed
         */
        function isClosed()
        {
            return !empty($this->account_closed);
        }

        /**
         * Whether this member is banned (the stored `banned` is set: by ban() here, or by Idno 1.x). A banned member cannot sign in, and no session, API key
         * or token of theirs is accepted, from the very next request (`Session` refuses them wherever it refuses a closed account); nothing is delivered in their
         * name to other servers, and their actor is gone. What they published stays where it was unless it is taken down (`Entity::moderate()`).
         *
         * @return bool True when the member is banned
         */
        function isBanned()
        {
            return !empty($this->banned);
        }

        /**
         * Ban this member. The caller saves the member. Every rule is checked here, so no page, route or plugin can skip one (canBeBannedBy()).
         *
         * Banning an administrator takes the administrator right away; lifting the ban does not give it back.
         *
         * @param  string $reason       Why, for the administrators. Never shown to anyone else.
         * @param  string $by_id        The record id of the administrator who is banning
         * @param  bool   $hide_profile Whether the member's profile is hidden too (see isHiddenByBan())
         * @return bool False (and nothing changed) if this member must not be banned by that administrator
         */
        function ban($reason, $by_id, $hide_profile = false)
        {
            if (!$this->canBeBannedBy($by_id)) {
                return false;
            }
            // The rule is asked of the stored member too, read just now: a ban another request saved since this member was loaded is seen (the window
            // between this read and the caller's save remains: two administrators acting at once can both be told yes)
            $stored = static::getByID((string) $this->getID());
            if ($stored instanceof User && $stored !== $this && !$stored->canBeBannedBy($by_id)) {
                return false;
            }

            $this->banChangedNotSaved = true;
            $this->banned = time();
            $this->ban_reason = trim(mb_substr(strip_tags((string) $reason), 0, 2000));
            $this->banned_by = (string) $by_id;
            $this->ban_hides_profile = (bool) $hide_profile;
            $this->setAdmin(false);

            return true;
        }

        /**
         * May this member be banned by the member with a given record id? Only by an administrator who can act (not banned, not being deleted); nobody can
         * ban themselves, and the last administrator who can sign in cannot be banned (a site always keeps somebody who can administer it). A member of no
         * kind a ban means anything for (a member of another site) is never banned.
         *
         * @param  string $by_id The record id of the administrator who would ban
         * @return bool True when the member with that record id may ban this member
         */
        function canBeBannedBy($by_id)
        {
            if (!is_string($by_id) || $by_id === '' || $this instanceof RemoteUser || $this->refersTo($by_id)) {
                return false;
            }
            $by = static::getByID($by_id);
            if (!$by instanceof User || $by instanceof RemoteUser || empty($by->admin) || $by->isBanned() || $by->isClosed()) {
                return false;
            }
            if (!empty($this->admin) && !$this->isBanned() && !$this->isClosed() && static::countUnbannedAdmins() <= 1) {
                return false;
            }

            return true;
        }

        /**
         * Lift this member's ban. The caller saves the member. An administrator's right, taken when the ban was made, is not given back.
         */
        function unban()
        {
            $this->banChangedNotSaved = true;
            $this->banned = false;
            $this->ban_reason = '';
            $this->banned_by = '';
            $this->ban_hides_profile = false;
        }

        /**
         * Makes a ban that is in force hide the member's profile and everything they made (what "hide everything" asks for). Nothing else of the ban
         * changes. The caller saves the member.
         *
         * @return bool False when the member is not banned
         */
        function hideByBan()
        {
            if (!$this->isBanned()) {
                return false;
            }
            $this->banChangedNotSaved = true;
            $this->ban_hides_profile = true;

            return true;
        }

        /**
         * Is this member banned in a way that hides their profile from everyone but the administrators? The profile page then answers as if there were no
         * such member.
         *
         * @return bool True when the member is banned and their profile is hidden
         */
        function isHiddenByBan()
        {
            return $this->isBanned() && !empty($this->ban_hides_profile);
        }

        /**
         * When, why and by whom this member was banned. For administrators' pages only.
         *
         * @return array|null 'time', 'reason' and 'by' (the record id of the administrator), or null if the member is not banned
         */
        function getBan()
        {
            if (!$this->isBanned()) {
                return null;
            }

            return ['time' => (int) $this->banned, 'reason' => (string) $this->ban_reason, 'by' => (string) $this->banned_by];
        }

        /**
         * How many administrators the site has who can sign in: not banned, and their account not being deleted (the one place the count is made).
         *
         * @return int The number of administrators who can sign in
         */
        static function countUnbannedAdmins()
        {
            return static::countAdministrators();
        }

        /**
         * Whether the account with this record id is closed: the stored set of closed accounts (AccountRegistry), read with the settings, so it costs no statement and
         * does not depend on the cache.
         *
         * @param  string $id The account's record id
         * @return bool True when the id is a string naming a closed account
         */
        static function isClosedId($id)
        {
            return is_string($id) && \Idno\Core\AccountRegistry::isClosedId($id);
        }

        /// Whether the deprecation line of uuidIsClosed() was logged in this process
        private static $closedDeprecationLogged = false;

        /**
         * Whether the account with this public id (or record id) is closed.
         *
         * @deprecated Use User::isClosedId() with the account's record id.
         * @param  mixed $uuid A record id, or a public id (an address)
         * @return bool False for anything that names no account
         */
        static function uuidIsClosed($uuid)
        {
            if (!self::$closedDeprecationLogged) {
                self::$closedDeprecationLogged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: User::uuidIsClosed() is deprecated; use User::isClosedId() with the account\'s record id.');
            }

            if (!is_string($uuid) || $uuid === '') {
                return false;
            }
            if (str_contains($uuid, '/')) {
                // a public id (an address): the record it names, through the resolver
                $named = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class)->resolve($uuid);
                $uuid  = $named !== null && $named->kind === \Idno\Identity\ResolvedRecord::ENTITY ? $named->id : '';
            }

            return self::isClosedId($uuid);
        }

        /**
         * Closes the account: the first step of deleting it, made before anything is removed, in one save. It is marked as being deleted, its password
         * stops working and the marker its sessions are bound to changes (every session of it ends, as at a change of password), its API key, a password
         * recovery code and every IndieAuth code and token are removed, and the event `account/closed` is triggered once (the ActivityPub plugin tells the followers that the actor
         * is gone, signing with the key the account still has). Closing a closed account does nothing and is true. The handle and the email address stay
         * taken until the account is deleted.
         *
         * @return bool Whether the account is closed (false: it could not be saved, and nothing was changed)
         */
        function close()
        {
            $id = (string) $this->getID();
            if ($this->isClosed()) {
                // (closed already: the set is asserted again, so that a settings save from a stale copy that took the account out does not leave the posts listed)
                try {
                    if (!\Idno\Core\AccountRegistry::isClosedId($id)) {
                        \Idno\Core\AccountRegistry::markClosed($id);
                    }
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->error('A closed account could not be put back in the stored set of closed accounts: ' . get_class($e));
                }

                return true;
            }
            // The set that keeps the account's posts out of every listing is written BEFORE the account is marked, and a failure to write it is a failure to close
            // (nothing is changed): hiding the posts a moment early is harmless, and an account closed with its posts listed is not closed
            if (\Idno\Core\AccountRegistry::closedIsFull()) {
                return false;
            }
            try {
                \Idno\Core\AccountRegistry::markClosed($id);
            } catch (\Throwable $e) {
                \Idno\Core\Idno::site()->logging()->error('A closed account could not be added to the stored set of closed accounts: ' . get_class($e));

                return false;
            }
            $previous = [$this->account_closed, $this->password, $this->password_generation, $this->apikey, $this->indieauth_codes, $this->indieauth_tokens, $this->password_recovery_code];
            $this->account_closed      = time();
            $this->password            = self::passwords()->hash(bin2hex(random_bytes(24))); // a real hash of a password nobody knows: a login costs what a wrong password costs
            $this->passwordHashChanged = true;
            $this->password_generation = bin2hex(random_bytes(16));
            $this->passwordMarkerChanged = true;
            $this->apikey              = '';
            $this->indieauth_codes     = [];
            $this->indieauth_tokens    = [];
            $this->clearPasswordRecoveryCode();
            if (!$this->save(true)) {
                [$this->account_closed, $this->password, $this->password_generation, $this->apikey, $this->indieauth_codes, $this->indieauth_tokens, $this->password_recovery_code] = $previous;
                $this->passwordHashChanged   = false;
                $this->passwordMarkerChanged = false;
                try {
                    \Idno\Core\AccountRegistry::unmarkClosed($id);
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->error('A closed set could not be put back: ' . get_class($e));
                }

                return false;
            }
            try {
                \Idno\Core\Idno::site()->events()->triggerEvent('account/closed', ['object' => $this]);
            } catch (\Throwable $e) {
                // The account is closed whatever a plugin's listener does about it
                \Idno\Core\Idno::site()->logging()->error('A listener of account/closed failed: ' . get_class($e));
            }

            return true;
        }

        /**
         * A closed account's profile is for administrators alone, and nobody else reads its record.
         *
         * @param  string $user_id A member's record id; empty for the signed-in member
         * @return bool True when the member may read this record; for a closed account only an administrator may
         */
        function canRead($user_id = '')
        {
            if ($this->isClosed()) {
                if (empty($user_id)) {
                    $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
                }
                $viewer = $user_id ? static::getByIdCached($user_id) : false;

                return $viewer instanceof User && $viewer->isAdmin();
            }

            return parent::canRead($user_id);
        }

        /**
         * Delete this account, and everything it owns. Deleting an account is a job in two stages, and the account is closed (close()) before anything
         * is removed. Then the content goes entity by entity (deleteContent()), and the account record last, only when nothing it owns is left.
         *
         * With the asynchronous queue the content is removed by a worker (the event `account/remove`, run as nobody, naming the account by its id; it
         * queues itself again while it makes progress): the account is closed and false is returned. With the synchronous queue the job runs here for a
         * bounded time (the setting `account_removal_seconds`, else 60% of PHP's time limit, else half a minute), and what is left is done AFTER THE
         * RESPONSE, with no time limit (AfterResponse::later()); the Users page's "Continue deleting" is the fallback when that did not finish. From the command line
         * (a test's tearDown, a console command) it is all done here. Every step is idempotent.
         *
         * Per-post announcements are not made (AccountContent::whileRemoving()): the followers are told once, when the account is closed, that the actor is gone.
         *
         * Nothing is deleted without the same permission checks as other entities: this method does not check canEdit(), so the caller
         * (the Users page, a console command) must.
         *
         * @return bool True only when the account record is gone by the time this returns. False when the removal continues in the background or after the
         *              response (a message tells the signed-in administrator), or when it could not be closed or finished.
         */
        function delete()
        {
            $site    = \Idno\Core\Idno::site();
            $session = $site->session();
            $lang    = $site->language();
            if (!$this->isClosed() && \Idno\Core\AccountRegistry::closedIsFull()) {
                $session->addErrorMessage($lang->_("Too many accounts are being deleted at once. Wait until some of them are gone, then try again."));

                return false;
            }
            if (!$this->close()) {
                $session->addErrorMessage($lang->esc_("%s could not be closed, so nothing was deleted. Please try again.", [$this->getTitle()]));

                return false;
            }
            if ($site->queue()->isAsynchronous()) {
                if ($site->queue()->enqueue('default', self::REMOVE_EVENT, ['account_id' => (string) $this->getID()], false) === false) {
                    $session->addErrorMessage($lang->esc_("%s is closed, but removing the account could not be started. Delete it again to carry on.", [$this->getTitle()]));
                } else {
                    $session->addMessage($lang->esc_("%s is closed and is being deleted: its content is removed in the background, and the account when nothing of it is left.", [$this->getTitle()]));
                }

                return false;
            }
            if (defined('IDNO_CONSOLE') || in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
                do {
                    $outcome = $this->removeAccount();
                } while ($outcome === 'time');
            } else {
                $outcome = $this->removeAccount(self::CONTENT_BATCH, self::removalSeconds());
            }
            if ($outcome === 'removed') {
                return true;
            }
            if ($outcome === 'time') {
                $id = (string) $this->getID();
                \Idno\Core\AfterResponse::later(static function () use ($id): void {
                    $user = User::getByID($id);
                    while ($user instanceof User && $user->isClosed() && $user->removeAccount(self::CONTENT_BATCH, 25.0) === 'time') {
                        // each pass that says 'time' has removed something: this ends
                    }
                });
                $session->addMessage($lang->esc_("%s is closed and is being deleted: the rest of its content is being deleted now.", [$this->getTitle()]));
            } else if ($outcome === 'busy') {
                $session->addMessage($lang->esc_("%s is being deleted by another job already.", [$this->getTitle()]));
            } else {
                $session->addErrorMessage($lang->esc_("%s is closed and is being deleted, but something that belongs to it could not be deleted (a plugin may have refused). The list of users says what is left. Delete it again to try again.", [$this->getTitle()]));
            }

            return false;
        }

        /**
         * The time one run of the removal works for: the setting `account_removal_seconds` (in `config.ini` or `IDNO_ACCOUNT_REMOVAL_SECONDS`; no form sets it), kept
         * between 0 and 60% of PHP's time limit (an hour where there is none); null when it is not set, for deleteContent()'s default.
         *
         * @return float|null Seconds
         */
        static function removalSeconds()
        {
            $setting = \Idno\Core\Idno::site()->config()->account_removal_seconds;
            if (!is_numeric($setting) || !is_finite((float) $setting)) {
                return null;
            }
            $limit = (int) ini_get('max_execution_time');

            return max(0.0, min((float) $setting, $limit > 0 ? $limit * 0.6 : 3600.0));
        }

        /**
         * The job of deleting a closed account, as far as it gets in $seconds: its content (deleteContent()) and, when nothing is left, the account
         * record, quietly (AccountContent::whileRemoving()). One job runs at a time: it holds a claim on the stored state (`account_removing_until`, `account_removing_by`) for
         * a few minutes, and a claim that is stale (a job that was killed) is taken over.
         *
         * When the account is gone its handle is reserved (AccountRegistry) and it leaves the stored set of closed accounts. When it is not, what remains and why is
         * stored on it (`account_removal`), for the list of users to say.
         *
         * @param  int        $batch   How many records to look up at a time (see deleteContent())
         * @param  float|null $seconds The time to work for (see deleteContent())
         * @return string 'removed' (the account is gone), 'time' (some of it was removed and there is more: call again), 'refused' (something remains that could not be
         *                removed, and this call removed nothing: stop, and look at what is stored) or 'busy' (another job holds the claim)
         */
        function removeAccount($batch = self::CONTENT_BATCH, $seconds = null)
        {
            $token = bin2hex(random_bytes(8));
            if (!\Idno\Core\AccountRegistry::isClosedId((string) $this->getID())) {
                \Idno\Core\AccountRegistry::markClosed((string) $this->getID()); // (asserted again by every run: see close())
            }
            $fresh = static::getByID((string) $this->getID());
            if ($fresh instanceof User && (int) $fresh->account_removing_until > time() && (string) $fresh->account_removing_by !== '') {
                return 'busy';
            }
            $this->account_removing_until = time() + 300;
            $this->account_removing_by    = $token;
            $this->save(true);
            $check = static::getByID((string) $this->getID());
            if (!$check instanceof User || (string) $check->account_removing_by !== $token) {
                return 'busy'; // another job took the claim in the same moment
            }
            $id      = (string) $this->getID();
            $handle  = (string) $this->handle;
            $removed = false;
            try {
                $outcome = \Idno\Core\AccountContent::whileRemoving(
                    function () use ($batch, $seconds, $id) {
                        $result = $this->deleteContent($batch, $seconds);
                        if ($result !== 'done') {
                            return $result;
                        }
                        $this->removeReferences();
                        if (!parent::delete()) {
                            return 'refused';
                        }
                        $this->forgetInFollowLists($id);

                        return 'removed';
                    }
                );
                $removed = $outcome === 'removed';

                return $outcome;
            } finally {
                if ($removed) {
                    // Each on its own: a failure of one never loses the other or turns a deletion that worked into an error (a stale entry of the closed set is
                    // dropped by the next write of the set)
                    if ($handle !== '') {
                        try {
                            \Idno\Core\AccountRegistry::reserveHandle($handle, $id); // (first: a process that stops before this leaves the handle kept back)
                        } catch (\Throwable $e) {
                            \Idno\Core\Idno::site()->logging()->warning('The handle of a deleted account could not be reserved: ' . get_class($e));
                        }
                    }
                    try {
                        \Idno\Core\AccountRegistry::unmarkClosed($id);
                    } catch (\Throwable $e) {
                        \Idno\Core\Idno::site()->logging()->warning('A deleted account could not be taken out of the stored set of closed accounts: ' . get_class($e));
                    }
                } else {
                    $this->account_removing_until = 0;
                    $this->account_removing_by    = '';
                    $this->account_removal        = $this->removalReport ?: false;
                    $this->save(true);
                }
            }
        }

        /// What the last deleteContent() left: ['classes' => [class => count], 'at' => time, 'reason' => string]; empty when it left nothing
        private $removalReport = [];

        /**
         * Takes out of the rest of the site what only pointed at this account and belongs to nobody else, once its content is gone: its place in the access groups other members made (the groups of the
         * people they follow included) and the invitations it sent; its entry in the lists of the people other members follow is a job of its own, after the record
         * is gone (forgetInFollowLists()). Another member's posts are never touched: a like or reply this member left on one stays on it under the name it was made with (an annotation
         * lives inside the post it is on, which is the other member's, and finding them would mean reading every post). Every step is idempotent, and one
         * that fails is logged and left for nobody else to depend on: the account is still removed (a name in a list that names no one is read as nobody).
         */
        private function removeReferences()
        {
            $site   = \Idno\Core\Idno::site();
            $db     = $site->db();
            $before = $db->getIgnoreAccess();
            $db->setIgnoreAccess(true);
            try {
                $id    = (string) $this->getID();
                $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
                foreach (['access groups' => 'removeFromAccessGroups', 'invitations' => 'removeInvitations'] as $what => $step) {
                    try {
                        $this->$step($store, $id);
                    } catch (\Throwable $e) {
                        $site->logging()->warning('Account removal could not clear the ' . $what . ' that name the account: ' . get_class($e));
                    }
                }
            } finally {
                $db->setIgnoreAccess($before);
            }
        }

        /// Records are read this many at a time when what names a removed account is looked for
        const REFERENCE_BATCH = 100;

        /**
         * Takes a removed account out of the read, write and admin lists of every access group that has it, saving each group. A group that
         * cannot be changed is passed over.
         *
         * @param \Idno\Storage\RecordStore $store The record store the access groups are found in
         * @param string $id The record id of the removed account
         */
        private function removeFromAccessGroups(\Idno\Storage\RecordStore $store, $id)
        {
            foreach (['read', 'write', 'admin'] as $right) {
                $criteria = \Idno\Storage\Criteria::fromLegacyArray(['entity_subtype' => AccessGroup::class, $right => $id]);
                $skip     = 0;
                while ($records = $store->find('entities', $criteria, self::REFERENCE_BATCH, $skip)) {
                    foreach ($records as $record) {
                        $group = AccessGroup::getByID((string) ($record['_id'] ?? ''));
                        if ($group instanceof AccessGroup && $group->removeMember($id, $right) && $group->save(true)) {
                            continue;
                        }
                        $skip++; // (one that cannot be changed is passed over, so that the walk ends)
                    }
                }
            }
        }

        /**
         * Starts the clean-up of other members' follow lists, once the account is gone. It is a job of its own and not a part of the removal, so that a site with
         * many members never makes the removal wait for it: with the asynchronous queue it is the event `account/forget` (a worker, which tries it again when a
         * page fails); otherwise it is done at once from the command line, and after the response from a page. Where nothing can retry it (the synchronous queue),
         * a failure is logged, and the entry it could not remove names no one (a person whose record is gone is no one to follow).
         *
         * @param string $id The record id of the removed account
         */
        private function forgetInFollowLists($id)
        {
            $site = \Idno\Core\Idno::site();
            if ($site->queue()->isAsynchronous()) {
                if ($site->queue()->enqueue('default', self::FORGET_EVENT, ['account_id' => $id], false) === false) {
                    $site->logging()->warning('The clean-up of the follow lists of a deleted account could not be queued.');
                }

                return;
            }
            // After a web response the whole clean-up has a time limit; on the command line it has none
            $limit = defined('IDNO_CONSOLE') || in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? null : self::INLINE_FORGET_SECONDS;
            $work  = static function () use ($id, $limit) {
                try {
                    self::forgetFromFollowListsWithin($id, self::CONTENT_BATCH, $limit);
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('The follow lists of a deleted account could not all be cleaned: ' . get_class($e));
                }
            };
            if (defined('IDNO_CONSOLE') || in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
                $work();
            } else {
                \Idno\Core\AfterResponse::later($work);
            }
        }

        /// The most time the clean-up of follow lists takes after a web response
        const INLINE_FORGET_SECONDS = 20.0;

        /**
         * Cleans every member's follow list of the account without a queue to retry, page after page: one member who cannot be saved does not stop the rest,
         * and what could not be done is logged once at the end, as is a stop because the time was up.
         *
         * @param  string     $id      the record id of the account that is gone
         * @param  int        $batch   members read at a time
         * @param  float|null $seconds the total time to work for, null for no limit
         * @return string 'done', 'failed' (some lists could not be saved) or 'time' (the time was up first)
         */
        public static function forgetFromFollowListsWithin($id, $batch, $seconds): string
        {
            $deadline = $seconds === null ? null : microtime(true) + $seconds;
            $after    = null;
            $failed   = 0;
            do {
                $left  = $deadline === null ? 25.0 : max(0.0, $deadline - microtime(true));
                $after = self::forgetFromFollowLists($id, $batch, $left, $after, $failed);
                if ($after !== null && $deadline !== null && microtime(true) >= $deadline) {
                    \Idno\Core\Idno::site()->logging()->warning('The clean-up of the follow lists of a deleted account stopped when its time was up; the entries left name no one.');

                    return 'time';
                }
            } while ($after !== null);
            if ($failed > 0) {
                \Idno\Core\Idno::site()->logging()->warning('The follow lists of ' . $failed . ' members could not be saved while a deleted account was taken out of them.');

                return 'failed';
            }

            return 'done';
        }

        /**
         * Takes the account out of the lists of the people other members follow, one page of members at a time, newest first by `created` and then `_id`, the place
         * being a member and not a count (a member who goes or arrives meanwhile moves nobody past it). Safe to run twice. A member whose list cannot be saved does
         * not stop the members after them: when the call has read what it was to, it raises a RuntimeException (so that whoever runs it tries again), or, when a
         * count is passed in $failed, adds the number of members to it and raises nothing.
         *
         * @param  string                                     $id      the record id of the account that is gone
         * @param  int                                        $batch   members read at a time
         * @param  float                                      $seconds the time to work for: when it is up the place reached is returned
         * @param  array{created: int, id: string}|null       $after   the place the last call reached, null to start
         * @param  int|null                                   $failed  counts the members whose list could not be saved, instead of raising
         * @return array{created: int, id: string}|null the place to go on from, or null when every member has been read
         */
        public static function forgetFromFollowLists($id, $batch, $seconds, $after = null, &$failed = null)
        {
            $store    = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
            $deadline = microtime(true) + $seconds;
            $db       = \Idno\Core\Idno::site()->db();
            $before   = $db->getIgnoreAccess();
            $db->setIgnoreAccess(true);
            $count    = 0;
            try {
                $place = \Idno\Core\AccountContent::whileRemoving(
                    static function () use ($store, $id, $batch, $deadline, $after, &$count) {
                        $batch = max(1, (int) $batch);
                        for (;;) {
                            $records = self::membersAfter($store, $after, $batch);
                            if ($records === []) {
                                return null;
                            }
                            $started = $after;
                            foreach ($records as $record) {
                                // (a record without a usable `created` counts as the oldest, so that the place only ever moves on)
                                try {
                                    $created = \Idno\Storage\RecordIndex::created($record, 0);
                                } catch (\InvalidArgumentException $e) {
                                    $created = 0;
                                }
                                $after = ['created' => $created, 'id' => (string) ($record['_id'] ?? '')];
                                $following = $record['following'] ?? null;
                                // (a list written by 1.x holds some of the people as values, under number keys)
                                if (!is_array($following) || (!array_key_exists($id, $following) && !in_array($id, $following, true))) {
                                    continue;
                                }
                                $member = User::getByID((string) $record['_id']);
                                if (!$member instanceof User) {
                                    continue;
                                }
                                $people = $member->getFollowingArray();
                                unset($people[$id]);
                                $member->following = $people;
                                if (!$member->save(true)) {
                                    $count++;
                                }
                            }
                            if ($started !== null && ($after['created'] > $started['created'] || ($after['created'] === $started['created'] && strcmp($after['id'], $started['id']) >= 0))) {
                                return null; // the place did not move on (a store that orders otherwise than this walk): it ends
                            }
                            if (microtime(true) >= $deadline) {
                                return $after;
                            }
                        }
                    }
                );
            } finally {
                $db->setIgnoreAccess($before);
            }
            if ($failed !== null) {
                $failed += $count;
            } else if ($count > 0) {
                throw new \RuntimeException('A follow list could not be saved.');
            }

            return $place;
        }

        /**
         * The next page of member records after the place given, by `created` (newest first) and then `_id`; the first page when there is none.
         *
         * @param \Idno\Storage\RecordStore $store The record store the members are read from
         * @param array{created: int, id: string}|null $after The place the last page reached (the `created` time and record id of the last member read); null for the first page
         * @param int $batch The most records to return
         * @return list<array<string, mixed>> The member records of the page; empty when there are none after the place
         */
        private static function membersAfter(\Idno\Storage\RecordStore $store, $after, $batch)
        {
            $subtype = ['entity_subtype' => User::class];
            if ($after === null) {
                return array_values($store->find('entities', \Idno\Storage\Criteria::fromLegacyArray($subtype), $batch, 0));
            }
            $zone = date_default_timezone_get();
            // A `created` operand is a date read in PHP's time zone: UTC, which has no hour that happens twice
            date_default_timezone_set('UTC');
            try {
                $time = gmdate('Y-m-d H:i:s', $after['created']);
                $page = array_values($store->find('entities', \Idno\Storage\Criteria::fromLegacyArray($subtype + ['created' => $time, '_id' => ['$lt' => $after['id']]]), $batch, 0));
                if (count($page) < $batch) {
                    $older = $store->find('entities', \Idno\Storage\Criteria::fromLegacyArray($subtype + ['created' => ['$lt' => $time]]), $batch - count($page), 0);
                    $page  = array_merge($page, array_values($older));
                }

                return $page;
            } finally {
                date_default_timezone_set($zone);
            }
        }

        /**
         * Deletes the invitations a removed account owns or sent.
         *
         * @param \Idno\Storage\RecordStore $store The record store the invitations are found in
         * @param string $id The record id of the removed account
         */
        private function removeInvitations(\Idno\Storage\RecordStore $store, $id)
        {
            foreach (['owner', 'invited_by'] as $field) {
                $criteria = \Idno\Storage\Criteria::fromLegacyArray(['entity_subtype' => Invitation::class, $field => $id]);
                $skip     = 0;
                while ($records = $store->find('entities', $criteria, self::REFERENCE_BATCH, $skip)) {
                    foreach ($records as $record) {
                        $invitation = Invitation::getByID((string) ($record['_id'] ?? ''));
                        $invitation instanceof Invitation && $invitation->delete();
                        if ($store->findById('entities', (string) ($record['_id'] ?? '')) !== null) {
                            $skip++;
                        }
                    }
                }
            }
        }

        /**
         * The avatar is a stored file of the account, and goes with it. Entity::delete() calls this once the record is gone.
         *
         * @return bool Always true
         */
        function deleteData()
        {
            $id = strtok((string) $this->icon, '/');
            if (is_string($id) && preg_match('/^[a-f0-9]{24}(?:[a-f0-9]{8})?$/i', $id)) {
                try {
                    if ($file = \Idno\Entities\File::getByID($id)) {
                        $file->delete();
                    }
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('Could not delete the avatar of a deleted account: ' . get_class($e));
                }
            }

            return true;
        }

        /**
         * Delete what this account owns, one entity at a time, until it is all gone or the time is up. What it owns is every RAW RECORD of the entity
         * collections whose owner is the account, found through the record store (so a record whose class no longer exists, or whose class cannot be built, is
         * found and counted too), except the site's own content (AccountContent). An entity that can be built is deleted through its own delete(), so its
         * hooks run and its files go; one that cannot is removed as a record, with the files its document names. PROGRESS IS ROWS GONE: after each delete the
         * record is read again by its id, and one that is still there (a delete() that said yes and left it, a listener that refused) is refused and not tried
         * again in this call. The time is checked after each entity, and at least one is done for each call.
         *
         * 'done' is said only when a COUNT of what the account still owns equals what was walked past and kept on purpose, so the account is removed only when
         * nothing of it is left. A store that cannot be read is not "nothing left": it ends the call.
         *
         * A refusal is traced: one log line for each class with the count and a few ids (never content), and `$removalReport` for the list of users.
         *
         * @param  int        $batch   How many records to look up at a time
         * @param  float|null $seconds The time to work for (null: well inside PHP's time limit for a request, or half a minute where there is none)
         * @return string 'done'; 'time' (rows were removed and there is more, or the time is up: call again); 'refused' (rows remain that cannot be removed, or the store
         *                could not be read, and nothing was removed: stop)
         */
        function deleteContent($batch = self::CONTENT_BATCH, $seconds = null)
        {
            $batch    = max(1, (int) $batch);
            $limit    = (int) ini_get('max_execution_time');
            $seconds  = $seconds ?? ($limit > 0 ? $limit * 0.6 : 30.0);
            $deadline = microtime(true) + $seconds;
            $id       = (string) $this->getID();
            $db       = \Idno\Core\Idno::site()->db();
            $store    = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
            $criteria = \Idno\Storage\Criteria::fromLegacyArray(['owner' => $id]);
            $before   = $db->getIgnoreAccess();
            $abort    = ignore_user_abort(true); // the entity the request is in the middle of is finished, with its files
            $db->setIgnoreAccess(true);
            $this->removalReport = [];
            try {
                $kept     = 0;
                $removed  = 0;
                $refused  = [];
                $unreadable = false;
                $timeUp   = false;
                try {
                    foreach (self::CONTENT_COLLECTIONS as $collection) {
                        $offset = 0; // the records of the collection that stay where they are: the next batch begins after them
                        while (!$timeUp && ($records = $store->find($collection, $criteria, $batch, $offset))) {
                            foreach ($records as $record) {
                                if ($removed > 0 && microtime(true) >= $deadline) {
                                    $timeUp = true;
                                    break;
                                }
                                if (($record['_id'] ?? '') === $id || \Idno\Core\AccountContent::keeps($record)) {
                                    $kept++;
                                    $offset++;
                                    continue;
                                }
                                $this->removeOwnedRecord($record, $collection);
                                if ($store->findById($collection, (string) ($record['_id'] ?? '')) === null) {
                                    $removed++;
                                } else {
                                    $offset++;
                                    $class = (string) ($record['entity_subtype'] ?? '');
                                    $refused[$class === '' ? '(no class)' : $class][] = (string) ($record['_id'] ?? '');
                                }
                            }
                        }
                    }
                    $owned = 0;
                    foreach (self::CONTENT_COLLECTIONS as $collection) {
                        $owned += $store->count($collection, $criteria);
                    }
                } catch (\Throwable $e) {
                    $unreadable = true;
                    $owned = -1;
                    \Idno\Core\Idno::site()->logging()->error('Account removal could not read what the account owns: ' . get_class($e));
                }
                if ($refused !== []) {
                    $this->removalReport = ['classes' => array_map('count', $refused), 'at' => time(), 'reason' => 'refused'];
                    foreach ($refused as $class => $ids) {
                        \Idno\Core\Idno::site()->logging()->warning('Account removal: ' . count($ids) . ' record(s) of ' . preg_replace('/[\x00-\x1f\x7f]+/', ' ', substr($class, 0, 200)) . ' could not be removed (ids ' . implode(', ', array_slice(array_map(static fn ($id) => preg_replace('/[^A-Za-z0-9-]/', '', $id), $ids), 0, 3)) . '): a plugin\'s listener may have refused, or the class\'s delete() leaves the record');
                    }
                } else if ($unreadable) {
                    $this->removalReport = ['classes' => [], 'at' => time(), 'reason' => 'unreadable'];
                }
                if ($removed > 0 && ($timeUp || $refused !== [] || $unreadable)) {
                    return 'time';
                }
                if ($timeUp) {
                    return 'time';
                }
                if ($refused !== [] || $unreadable) {
                    return 'refused';
                }

                if ($owned === $kept) {
                    return 'done';
                }
                if ($removed > 0) {
                    return 'time';
                }
                $this->removalReport = ['classes' => [], 'at' => time(), 'reason' => 'count'];

                return 'refused';
            } finally {
                $db->setIgnoreAccess($before);
                ignore_user_abort($abort);
            }
        }

        /**
         * Removes one record the account owns. An entity that can be built is deleted through its own delete(); a record that cannot be built is removed as a
         * record, and the files its document names go with it. Whether it is gone is for the caller to read from the store.
         *
         * @param array  $record     The stored record, as the record store returns it
         * @param string $collection The collection the record is in
         */
        private function removeOwnedRecord(array $record, $collection)
        {
            $db     = \Idno\Core\Idno::site()->db();
            $entity = false;
            if ($collection === 'entities') {
                try {
                    $entity = $db->rowToEntity($record);
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('A record of a deleted account could not be loaded as an entity and is removed as a record: ' . get_class($e));
                }
            }
            if ($entity instanceof Entity) {
                try {
                    $entity->delete();
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->error('Deleting an entity of an account failed: ' . get_class($e));
                }

                return;
            }
            if (!$db->deleteRecord((string) ($record['_id'] ?? ''), $collection)) {
                return;
            }
            foreach ((array) ($record['attachments'] ?? []) as $attachment) {
                $id = is_array($attachment) ? (string) ($attachment['_id'] ?? '') : '';
                if ($id !== '' && ($file = \Idno\Entities\File::getByID($id))) {
                    $file->delete();
                }
            }
        }

        /**
         * Tells the administrator who asked, in the session's messages, why this account was not deleted or demoted (see whyNotRemovableBy()).
         *
         * @param string $why 'self' or 'last'
         */
        function explainWhyNotRemovable($why)
        {
            $session  = \Idno\Core\Idno::site()->session();
            $language = \Idno\Core\Idno::site()->language();
            if ($why === 'self') {
                $session->addErrorMessage($language->_("You can't take away your own administration rights or delete your own account here. Another administrator can."));
            } else {
                $session->addErrorMessage($language->esc_("%s is the only administrator, so nothing was changed.", [$this->getTitle()]));
            }
        }

        /**
         * Why an administrator may not delete this account or take its rights away: 'self' (their own), 'last' (the last administrator), or ''
         * when they may.
         *
         * @param  string $by_id The record id of the administrator who asks
         * @return string `self` for the administrator's own account, `last` for the last administrator, an empty string when removal is allowed
         */
        function whyNotRemovableBy($by_id)
        {
            if ($this->refersTo($by_id)) {
                return 'self';
            }
            // (an account that is closed was let through when it was closed: carrying on with its deletion is always allowed)
            if (!$this->isClosed() && !empty($this->admin) && static::countAdministrators() <= 1) {
                return 'last';
            }

            return '';
        }

        /**
         * The member as the JSON a page or the API prints: what an entity prints, without `updated` and `published`, and with the picture
         * (`image`) and the address of their profile elsewhere (`sameAs`) when they have listed one. It never includes the email address or the password.
         *
         * @return array<string, mixed> The member as an entity prints it, without `updated` and `published`
         */
        public function jsonSerialize(): mixed
        {
            $data          = parent::jsonSerialize();

            unset($data['updated']);
            unset($data['published']);

            $data['image'] = array('url' => $this->getIcon());
            if (!empty($this->profile['url'])) {
                $data['sameAs'] = $this->profile['url'];
            }

            return $data;
        }

        /**
         * The member as schema.org structured data, which every page of the member and of their posts publishes: it holds the member's name and never the account's email address,
         * which is private (an address the member lists on their profile is a link there).
         *
         * @param array $params Not used
         * @return array A schema.org `Person`
         */
        public function jsonLDSerialise(array $params = array())
        {
            $json = [
                '@context' => 'http://schema.org',
                '@type' => 'Person',
                'name' => $this->getName(),
                'image' => $this->getIcon(),
                'url' => $this->getURL(),
            ];
            if (!empty($this->profile['url'])) {
                $json['sameAs'] = $this->profile['url'];
            }

            return $json;
        }

    }

}
