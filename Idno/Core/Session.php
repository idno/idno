<?php

    /**
     * Session management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Entities\User;

    /**
     * Who is making this request, and what the visitor's session holds.
     *
     * A request is signed in one of two ways. A browser carries a session cookie and the session names the member
     * (the "session user"). An API client presents a credential of its own (a signed request, a bearer token, a plugin's
     * hook) and is authenticated statelessly: the member is held in memory for that request, nothing is written to a
     * session, and the request skips the form token. `currentUser()` answers for whichever applies, so most code asks only
     * that, or `isLoggedIn()` and `isAdmin()`.
     *
     * The class also keeps the one-off messages shown on the next page (`addMessage()`), and small values the session holds
     * (`set()`, `get()`, `remove()`). Which storage keeps sessions (the database, a plugin's handler, or files) is chosen when the
     * class starts. All of PHP's own session handling goes through `Idno\Security\NativeSession`.
     */
    class Session extends \Idno\Common\Component
    {

        private $user;

        /**
         * The user a stateless credential authenticated for this request (a signed API request, a bearer token, a plugin's
         * hook), held in memory only: it is never written to the session, and the browser session (if any) is untouched.
         * One process is one request on the web; the worker and the console never have one between messages.
         *
         * @var \Idno\Entities\User|null
         */
        private $statelessUser = null;

        /**
         * Whether a stateless credential authenticated this request (the request is an API request).
         *
         * @var bool
         */
        private $apiRequest = false;

        private $storageHandler = false;

        private $deprecationLogged = false;

        private $uuidDeprecationLogged = false;

        /**
         * Whether this request started the session it runs in (it carried no session cookie, or one for a session that does
         * not exist): only such a session is destroyed when an API request ends. The anonymous session of a browser that
         * carried its cookie (a message waiting for it, a login half done) is not ours to destroy.
         *
         * @var bool
         */
        private $sessionStartedHere = false;

        /**
         * The user the browser session held when the request's authentication began or, once tryAuthUser() has finished,
         * when it ended (null: nobody). A plugin that logs a user on and only then calls setIsAPIRequest() is put right
         * against it (see setIsAPIRequest()).
         *
         * @var string|null
         */
        private $sessionUserAtAuth = null;

        private $authFinished = false;

        /**
         * The session's password fingerprint when the request's authentication began (see $sessionUserAtAuth): put back with the
         * user it belongs to when a login a plugin made is turned into a stateless authentication.
         *
         * @var string|null
         */
        private $fingerprintAtAuth = null;

        /**
         * The key of the session's fingerprint of the user's password marker (see passwordFingerprint()).
         */
        const PASSWORD_FINGERPRINT = 'password_fingerprint';

        private ?\Idno\Security\NativeSession $native = null;

        /**
         * The owner of PHP's session (the container's one): every call this class makes to PHP's session goes through it.
         *
         * @return \Idno\Security\NativeSession The container's owner of PHP's session
         */
        private function native(): \Idno\Security\NativeSession
        {
            return $this->native ??= Idno::container()->get(\Idno\Security\NativeSession::class);
        }

        private static ?\Idno\Security\SessionDirectoryReport $sessionDirectoryReport = null;

        /**
         * Where file sessions are kept (see Idno\Security\SessionDirectory); the line saying one cannot be used is throttled in the site's cache (Idno\Security\SessionDirectoryReport).
         *
         * @return array{path: ?string, own: bool, problem: ?string} The directory chosen (null when none), whether Idno made it, and what is wrong with it, if anything
         */
        private function sessionDirectory(): array
        {
            $boot       = Idno::container()->get(\Idno\Config\BootConfig::class)->all();
            $configured = $boot['session_path'] ?? null;
            $override   = $_SERVER['IDNO_SESSION_DIR'] ?? $_ENV['IDNO_SESSION_DIR'] ?? getenv('IDNO_SESSION_DIR');
            $chosen     = \Idno\Security\SessionDirectory::choose(
                is_string($configured) ? $configured : null,
                (string) ini_get('session.save_path'),
                is_string($override) ? $override : null,
                Idno::container()->getParameter('kernel.project_dir'),
                sys_get_temp_dir()
            );
            if ($chosen['problem'] !== null) {
                // the pool and the logger are asked for only now, when there is something to say
                $setting = is_string($override) && $override !== '' && str_contains($chosen['problem'], 'IDNO_SESSION_DIR') ? 'IDNO_SESSION_DIR' : 'session';
                self::$sessionDirectoryReport ??= new \Idno\Security\SessionDirectoryReport(
                    static fn () => Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class)
                );
                if (self::$sessionDirectoryReport->shouldSay($setting, $chosen['problem'])) {
                    try {
                        Idno::site()->logging()->warning($chosen['problem']);
                    } catch (\Throwable $e) {
                        // a warning must never block a sign-in
                    }
                }
            }

            return $chosen;
        }

        /**
         * Starts the session: picks where sessions are stored (the database, a plugin's handler named in `sessions_storage`,
         * or files in a directory of the site's own), opens it, gives it its first contents, registers the sign-in and sign-out
         * routes and the `/currentUser` route, and arranges two things for later. When a member's record is saved, the
         * session's copy of it is refreshed. When an API request ends, a session that request itself started is destroyed so
         * clients do not leave one behind per request.
         *
         * File sessions are used only on web requests, never on the command line.
         */
        function init()
        {
            // The ini values are set before any handler is installed, so that a handler a plugin supplies sees them
            $this->native()->configure(new \Idno\Security\SessionSettings((bool) \Idno\Common\Page::isSSL()));

            $sessions_handled = false;

            // If we're storing sessions in the database, then try to store it.
            if ((!$sessions_handled) && (Idno::site()->config()->sessions_database)) {
                $db = Idno::site()->db();
                if ($db instanceof \Idno\Common\SessionStorageInterface) {
                    if ($db->handleSession()) {
                        $this->storageHandler = $db;
                        $sessions_handled = true;
                    }
                }
            }

            // Try a pluggable session storage handler
            if ((!$sessions_handled) && (Idno::site()->config()->sessions_storage)) {
                $storage_class = Idno::site()->config()->sessions_storage;
                if (is_scalar($storage_class) && strcasecmp(ltrim((string) $storage_class, '\\'), 'Idno\\Data\\MySQL') === 0) {
                    // The old SQL backend has been removed: its session handler (the `session` table,
                    // same handler and options) is the db() service's, on the shared connection. The
                    // name is matched as PHP matched the class: in any case, leading backslash optional.
                    $db = Idno::site()->db();
                    if ($db instanceof \Idno\Legacy\RepositoryDataConcierge) {
                        $db->handleSession();
                    }
                } else if (class_exists("{$storage_class}")) {
                    if (is_subclass_of($storage_class, "Idno\\Common\\SessionStorageInterface")) {
                        $storage_class = new $storage_class();
                        if ($storage_class->handleSession()) {
                            $this->storageHandler = $storage_class;
                            $sessions_handled = true;
                        }
                    }
                }
            }

            // Fallback to files if no other session storage handler has been defined: PHP's own, in the configured directory
            $savePath   = $sessions_handled ? null : Idno::site()->config()->session_path;
            $collection = null;
            if (!$sessions_handled && !defined('IDNO_CONSOLE') && !in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && $this->native()->storesFiles()) {
                // Files, on a web request (never the command line: whoever ran first would own the directory against the web server): a directory of the site's own unless the boot configuration or PHP names one
                $chosen = $this->sessionDirectory();
                if ($chosen['path'] !== null) {
                    $savePath = $chosen['path'];
                }
                if ($chosen['own']) {
                    // a host that collects its own directory by cron (gc_probability 0) never collects this one
                    $collection = ['probability' => 1, 'divisor' => 1000];
                }
            }
            $this->native()->start(
                Idno::site()->config()->sessionname === null ? null : (string) Idno::site()->config()->sessionname,
                $savePath,
                $collection
            );
            $this->sessionStartedHere = !$this->native()->carriedCookie();

            $this->seedSession();

            // Update the session on save if we're saving the current user
            \Idno\Core\Idno::site()->events()->addListener(
                'save', function (\Idno\Core\Event $event) {

                    $eventdata = $event->data();
                    $object    = $eventdata['object'];

                    $current = $this->currentUser();
                    if (empty($object) || empty($current)
                        || !($object instanceof User) || !($current instanceof User)
                    ) {
                        return;
                    }

                    if ((string) $object->getID() !== (string) $current->getID()) {
                        return;
                    }

                    // The browser session's user is checked against the session; a stateless user has no session entry.
                    if (!$this->apiRequest && !empty($_SESSION['user_id'])) {
                        if ((string) $object->getID() !== (string) $_SESSION['user_id']) {
                            return;
                        }
                    }

                    $this->refreshSessionUser($object);

                    // The session that makes a change of the password keeps itself logged in: it takes the new marker
                    // (any other session of the user carries the old one, and ends at its next request).
                    // Only when THIS object changed it: a save of a stale object (a profile form) writes the stored marker, and
                    // a session that did not change the password must not take the new fingerprint with it.
                    if (!$this->apiRequest && !empty($_SESSION['user_id']) && $object->hasUnsavedPasswordChange()) {
                        $_SESSION[self::PASSWORD_FINGERPRINT] = $this->passwordFingerprint($object);
                    }

                }
            );

            // A stateless request authenticated nobody in the session (nothing of it is written there), so there is nothing to
            // log off at the end. The session the request itself started is destroyed, so that an API client does not leave
            // a session behind for each request; a session the request carried (the browser's, a member's or a visitor's
            // with a message waiting) is left alone.
            register_shutdown_function(
                function () {
                    $session = Idno::site()->session();
                    if ($session && $session->isAPIRequest() && $session->sessionStartedHere) {
                        $_SESSION = [];
                        $session->native()->destroy();
                    }
                }
            );
        }

        /**
         * A value taken from a request, for a log line: control characters replaced and at most 200 bytes.
         *
         * @param mixed $value The request value to print
         * @return string The value as text, safe to put in a log line
         */
        private static function forLog($value)
        {
            return \Idno\Http\Page\LogText::clean((string)$value);
        }

        /**
         * Gives a session what every session holds from its first request.
         */
        private function seedSession()
        {
            // A session is never empty: the database session handler (Symfony's PdoSessionHandler) destroys an empty
            // one when it writes, so a visitor with nothing else in the session would get a new id on the next
            // request, and the form token, which is bound to the session id, would no longer match.
            if (!isset($_SESSION['secure'])) {
                $_SESSION['secure'] = \Idno\Common\Page::isSSL();
            }

            // The session holds its form token from the first request: a page draws its forms after the session is closed
            // (`DefaultTemplate::drawPage()` closes it before the shell is drawn), and a token made then could not be stored.
            \Idno\Core\Bonita\Forms::token('', 0);
        }

        /**
         * After a logout: starts a new session (a new id, nothing of the old one) so that a message can wait in it for the
         * page the visitor lands on. logUserOff() has destroyed the old session, and its cookie is expired; this one's own
         * cookie follows it. Does nothing on a stateless request, which has no session to end.
         */
        function startNewSession()
        {
            if ($this->apiRequest) {
                return;
            }
            if ($this->native()->startNew()) {
                $_SESSION = [];
                $this->sessionStartedHere = true;
                \Idno\Core\Bonita\Forms::forgetToken();
                $this->seedSession();
            }
        }

        /**
         * What a session holds to tell whether its user's password has changed since it was made: a hash of the user's
         * password marker (`password_generation`, a random value only User::setPassword() writes: a real change of the
         * password, never the replacement of an old hash of the same password by a new one). Nothing of the password
         * or its hash: the marker is random. A user who has never changed their password since the marker was introduced
         * has none, and the fingerprint is that of an empty one.
         *
         * @param \Idno\Entities\User $user The member whose session is checked
         * @return string A hash of the member's password marker
         */
        private function passwordFingerprint(User $user)
        {
            return hash('sha256', (string)$user->password_generation);
        }

        /**
         * Writes the session to storage and closes it, so a long-running page does not hold the session's lock and block the
         * visitor's other requests. The session can be read but no longer changed afterwards. The visitor stays signed in.
         */
        function finishEarly()
        {
            $this->native()->close();
        }

        /**
         * The record id of the currently logged-in user, or null when nobody is: the value the session, the sign-in throttle and queued
         * work name a member by.
         *
         * @return string|null The record id, or null when nobody is signed in
         */
        function currentUserId(): ?string
        {
            $user = $this->currentUser();
            if ($user instanceof \Idno\Entities\User) {
                $id = $user->getID();

                return is_string($id) && $id !== '' ? $id : null;
            }

            return null;
        }

        /**
         * The record id of the currently logged-in user, or false if we're logged out.
         *
         * @deprecated This returned the member's public id (the address the member is published at); it returns the record id now, as
         *             currentUserId() does. A member's public id is `currentUser()->publicId()`.
         * @return string|false The record id, or false when nobody is signed in
         */

        function currentUserUUID()
        {
            if (!$this->uuidDeprecationLogged) {
                $this->uuidDeprecationLogged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: Session::currentUserUUID() is deprecated and returns the member\'s record id; use Session::currentUserId(); the address the member is published at is the public id of the member\'s record.');
            }

            return $this->currentUserId() ?? false;
        }

        /**
         * The same as isLoggedIn().
         *
         * @return bool True when someone is signed in
         * @see    Idno\Core\Session::isLoggedIn()
         */

        function isLoggedOn()
        {
            return $this->isLoggedIn();
        }

        /**
         * Is anyone signed in for this request: a member of the session, or the user a stateless credential authenticated?
         *
         * @return bool True when someone is signed in
         */
        function isLoggedIn()
        {
            if ($this->currentUser() instanceof \Idno\Entities\User) {
                return true;
            }

            return false;
        }

        /**
         * Whether someone is signed in and is an administrator.
         *
         * @return bool True when the signed-in user is an administrator, false when nobody is signed in
         */
        function isAdmin()
        {
            if ($this->isLoggedIn()) {
                return $this->currentUser()->isAdmin();
            }

            return false;
        }

        /**
         * Returns the currently logged-in user, if any: on an API request the user a stateless credential authenticated
         * for it (nobody when there is none), else the browser session's
         *
         * @return \Idno\Entities\User|false The user, or false when nobody is signed in.
         */

        function currentUser()
        {
            // A request that is an API request (it skips the form token) is the stateless user or nobody, never the
            // browser session's user, whatever cookie it carries and whatever became of the stateless user.
            if ($this->apiRequest) {
                return !empty($this->statelessUser) ? $this->statelessUser : false;
            }
            if (!empty($this->user)) {
                return $this->user;
            }

            return false;
        }

        /**
         * Queues a message in the session to show to the visitor on the next page they load. Messages show once, in the order added.
         *
         * @param string $message      The text of the message, as HTML: it is drawn as it is, so escape any text a visitor wrote
         * @param string $message_type This type of message; this will be added to the displayed message class, or returned as data
         */

        function addMessage($message, $message_type = 'alert-info')
        {
            if (empty($_SESSION['messages'])) {
                $_SESSION['messages'] = array();
            }
            $_SESSION['messages'][] = $this->getStructuredMessage($message, $message_type);
        }

        /**
         * Draws a message as HTML, without queueing it.
         *
         * @param  string $message      The text of the message, as HTML: it is drawn as it is, so escape any text a visitor wrote
         * @param  string $message_type The type of message: `alert-info` (the default), `alert-success`, `alert-warning` or `alert-danger`
         * @return string The message as HTML
         */
        function drawMessage($message, $message_type = 'alert-info')
        {
            return Idno::site()->template()
                ->__(['message' => $this->getStructuredMessage($message, $message_type)])
                ->draw('shell/messages/message');
        }

        /**
         * Draws a message that is already a structure (see getStructuredMessage()), as HTML.
         *
         * @param  array $message `message` and `message_type`, as getMessages() returns them.
         * @return string The message as HTML
         */
        function drawStructuredMessage($message)
        {
            return Idno::site()->template()
                ->__(['message' => $message])
                ->draw('shell/messages/message');
        }

        /**
         * Turns a string message into the structure the session stores and the templates draw.
         *
         * @param  string $message      The text of the message
         * @param  string $message_type The type of message, such as `alert-info`
         * @return array{message: string, message_type: string} The message and its type
         */
        function getStructuredMessage($message, $message_type = 'alert-info')
        {
            return ['message' => $message, 'message_type' => $message_type];
        }

        /**
         * Queues a message shown as an error (type `alert-danger`). See addMessage().
         *
         * @param string $message The text of the message, as HTML: it is drawn as it is, so escape any text a visitor wrote
         */
        function addErrorMessage($message)
        {
            $this->addMessage($message, 'alert-danger');
        }

        /**
         * Queues a message like addMessage(), but at the front of the list, so it shows before the ones already waiting.
         *
         * @param string $message      The text of the message
         * @param string $message_type This type of message; this will be added to the displayed message class, or returned as data
         */

        function addMessageAtStart($message, $message_type = 'alert-info')
        {
            if (empty($_SESSION['messages'])) {
                $_SESSION['messages'] = array();
            }
            array_unshift($_SESSION['messages'], array('message' => $message, 'message_type' => $message_type));
        }

        /**
         * Takes the waiting messages out of the session and returns them, so they are shown once.
         *
         * @return array The messages, each as the structure getStructuredMessage() makes. Empty when none are waiting.
         */
        function getAndFlushMessages()
        {
            $messages = $this->getMessages();
            $this->flushMessages();

            return $messages;
        }

        /**
         * The messages waiting in the session, left in place.
         *
         * @return array Empty when none are waiting.
         */
        function getMessages()
        {
            if (!empty($_SESSION['messages'])) {
                return $_SESSION['messages'];
            } else {
                return array();
            }
        }

        /**
         * Removes every waiting message from the session.
         */
        function flushMessages()
        {
            $messages                       = array();
            $_SESSION['messages']           = $messages;
            $_SESSION['last_message_flush'] = date('r', time());
        }

        /**
         * The record ids of the access groups the signed-in member may publish to.
         *
         * @return array Empty when nobody is signed in.
         */

        function getWriteAccessGroupIDs()
        {
            if ($this->isLoggedOn()) {
                return $this->currentUser()->getWriteAccessGroupIDs();
            }

            return array();
        }

        /**
         * The record ids of the access groups the current visitor may read from. A visitor who is not signed in can read
         * only `PUBLIC`.
         *
         * @return array The access group ids
         */

        function getReadAccessGroupIDs()
        {
            $group = array('PUBLIC');
            if ($this->isLoggedOn()) {
                $group = $this->currentUser()->getReadAccessGroupIDs();
            }

            return $group;
        }

        /**
         * Log the current user off. On a stateless request (see isAPIRequest()) that clears the user held in memory
         * and nothing else: the browser session, if the request carried one, and its cookie are left alone.
         * Otherwise the session is emptied and destroyed and its cookie expired. Triggers `user/logoff` first, with the user.
         *
         * @return true Always
         */

        function logUserOff()
        {

            \Idno\Core\Idno::site()->events()->triggerEvent(
                "user/logoff", array(
                "user"   => $this->currentUser() ?: null,
                )
            );

            if ($this->apiRequest) {
                $this->statelessUser = null;

                return true;
            }

            unset($_SESSION['user_id']);
            unset($this->user);

            // Unset all session variables, as per PHP docs.
            $_SESSION = [];

            // Really log the user off by destroying the cookie
            // See https://secure.php.net/manual/en/function.session-destroy.php
            $this->native()->expireCookie();

            $this->native()->destroy();

            return true;
        }

        /**
         * Keeps a value in the session under a name, for the visitor's later requests.
         *
         * @param string $name  The name the value is kept under
         * @param mixed  $value The value to keep
         */
        function set($name, $value)
        {
            $_SESSION[$name] = $value;
        }

        /**
         * Reads a value kept with set().
         *
         * @param  string $name The name the value was kept under
         * @return mixed The value, or false when there is none. A stored value that is empty (0, `''`, an empty array) also reads as false.
         */
        function get($name)
        {
            if (!empty($_SESSION[$name])) {
                return $_SESSION[$name];
            } else {
                return false;
            }
        }

        /**
         * Forgets a value kept with set().
         *
         * @param string $name The name the value was kept under
         */
        function remove($name)
        {
            unset($_SESSION[$name]);
        }

        /**
         * Called at the beginning of each request handler, attempts to authorize the request.
         *
         * Checks HTTP request headers to see if the request has been properly
         * signed for API access.
         *
         * If this is not an API request, then check the session for the logged in user's credentials.
         *
         * Triggers "user/auth/request" to give plugins an opportunity to implement their own auth mechanism.
         * Then "user/auth/success" or "user/auth/failure" depending on if a user was found for the provided credentials.
         *
         * A signed API request names the member in the `X-IDNO-USERNAME` header (a handle or an email address, and the older
         * `X-KNOWN-` names still work) and signs the request with the member's API key in `X-IDNO-SIGNATURE`. A closed or
         * banned member cannot authenticate this way. A failed API request is logged with the client's address.
         *
         * @return \Idno\Entities\User|false The logged-in user, or false otherwise
         */
        function tryAuthUser()
        {
            $this->authFinished = false;
            $this->sessionUserAtAuth = $_SESSION['user_id'] ?? null;
            $this->fingerprintAtAuth = $_SESSION[self::PASSWORD_FINGERPRINT] ?? null;
            // attempt to delegate auth to a plugin. A plugin authenticates a request by returning the User (the request is then
            // authenticated statelessly), or by calling authenticateStatelessly() itself.
            $return = \Idno\Core\Idno::site()->events()->triggerEvent('user/auth/request', [], false);
            if (!($return instanceof User)) {
                // Only a User authenticates a request: any other answer (a truthy string, say) is no authentication.
                $return = false;
            }
            if ($return instanceof User && !$this->isLoggedIn()) {
                $this->apiRequest = true;
                $return = $this->refreshSessionUser($return);
            }

            // auth standard API requests (check X-IDNO-* headers first, fall back to X-KNOWN-* for backwards compat)
            $apiUsername = $_SERVER['HTTP_X_IDNO_USERNAME'] ?? $_SERVER['HTTP_X_KNOWN_USERNAME'] ?? null;
            $apiSignature = $_SERVER['HTTP_X_IDNO_SIGNATURE'] ?? $_SERVER['HTTP_X_KNOWN_SIGNATURE'] ?? null;
            if (!$return && !empty($apiUsername) && !empty($apiSignature)) {
                \Idno\Core\Idno::site()->logging()->debug("Attempting to auth via API credentials");

                $t = \Idno\Core\Input::getInput('_t');
                if (empty($t)) {
                    \Idno\Core\Idno::site()->template()->setTemplateType('json');
                }

                $user = \Idno\Entities\User::getByHandle($apiUsername);
                if (empty($user)) {
                    $user = \Idno\Entities\User::getByEmail($apiUsername);
                }
                if (!empty($user) && ($user->isClosed() || $user->isBanned())) {
                    $user = null; // an account that is being deleted has no key: it is as if nobody has the name
                }
                if (!empty($user)) {
                    \Idno\Core\Idno::site()->logging()->debug("API auth found user by username: " . self::forLog($apiUsername) . " - " . $user->getName());

                    $key  = $user->getAPIkey();

                    if ((new \Idno\Security\ApiSignatureVerifier())->verify((string) ($_SERVER['REQUEST_URI'] ?? ''), (string) $key, (string) $apiSignature)) {
                        $this->apiRequest = true;
                        \Idno\Core\Idno::site()->logging()->debug("API auth verified signature for user: " . $user->getName());
                        // The user is held in memory for this request: nothing is written to the session.
                        $return = $this->refreshSessionUser($user);
                    } else {
                        \Idno\Core\Idno::site()->logging()->debug("API auth failed signature validation for user: " . $user->getName());
                        \Idno\Core\Idno::site()->logging()->debug("Please read http://docs.idno.co/en/latest/developers/plugins/api/ for further details.");
                    }
                } else {
                    \Idno\Core\Idno::site()->logging()->debug("API User given in X_IDNO_USERNAME ('" . self::forLog($apiUsername) . "') could not be found.");
                }
            }

            // auth via session credentials (a stateless request never authenticates by the session)
            if (!$return && !$this->apiRequest) {
                $this->refreshCurrentSessionuser();
                $return = $this->currentUser();
            }

            if ($this->isAPIRequest()) {
                if (!\Idno\Common\Page::isSSL() && !\Idno\Core\Idno::site()->config()->disable_cleartext_warning) {
                    $this->addErrorMessage(\Idno\Core\Idno::site()->language()->_("Warning: Access credentials were sent over a non-secured connection! To disable this warning set disable_cleartext_warning in your config.ini"));
                }
                // If this is an API request but we're not logged in, set page response code to access denied
                if (!$return) {
                    $ip = $_SERVER['REMOTE_ADDR'];
                    if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                        $proxies = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']); // We are behind a proxy
                        $ip      = trim($proxies[0]);
                    }

                    \Idno\Core\Idno::site()->logging()->error("API Login failure from " . self::forLog($ip));
                }
            }

            $return = \Idno\Core\Idno::site()->events()->triggerEvent(
                $return ? "user/auth/success" : "user/auth/failure", array(
                "user"   => $return,
                "is api" => $this->isAPIRequest(),
                ), $return
            );

            $this->sessionUserAtAuth = $_SESSION['user_id'] ?? null;
            $this->authFinished = true;
            $this->endSessionStartedHere();

            return $return;
        }

        /**
         * A stateless request that STARTED its session (it carried no cookie, or one for a session that does not exist) ends it here, while it
         * is still open: a page that draws closes the session before the request ends, and a session cannot be destroyed once it is closed. The
         * session's cookie is taken off the response, and `$_SESSION` stays an array in memory for the rest of the request (a message added later
         * is drawn, nothing is stored). A session the request CARRIED is left alone.
         */
        private function endSessionStartedHere(): void
        {
            if (!$this->apiRequest || !$this->sessionStartedHere || !$this->native()->isActive()) {
                return;
            }
            // what this request has said so far (the warning about a connection in the clear) is drawn with it: the messages stay in memory
            $messages = $_SESSION['messages'] ?? [];
            $_SESSION = $messages === [] ? [] : ['messages' => $messages];
            $this->native()->destroy();
            $this->removeSessionCookie();
        }

        /**
         * Signs the user in for this request (the caller has already checked the credentials: this does not).
         *
         * In a browser session it gives the session a new id and a new form token. A user whose email is blocked, or who is
         * closed or banned, is not signed in: the current user is logged off instead. Triggers `user/auth/success` (or
         * `user/auth/failure`) and then `user/logon`.
         *
         * @param  \Idno\Entities\User $user The user whose credentials the caller has checked
         * @return \Idno\Entities\User|false The signed-in user, or false when the user may not sign in.
         */

        function logUserOn(\Idno\Entities\User $user)
        {
            if (\Idno\Core\Idno::site()->config()->emailIsBlocked($user->email) || $user->isClosed() || $user->isBanned()) {
                $this->logUserOff();

                return false;
            }
            $return = $this->refreshSessionUser($user);
            if ($return && !$this->apiRequest) {
                $_SESSION[self::PASSWORD_FINGERPRINT] = $this->passwordFingerprint($return);
            }
            if (!$this->apiRequest) {
                $this->native()->regenerate();
                // The form token belongs to the session id it was made for: the next form carries a new one.
                \Idno\Core\Bonita\Forms::forgetToken();
            }

            // user/auth/success event needs to be triggered here
            $return = \Idno\Core\Idno::site()->events()->triggerEvent(
                $return ? "user/auth/success" : "user/auth/failure", array(
                "user"   => $return,
                "is api" => $this->isAPIRequest(),
                ), $return
            );

            \Idno\Core\Idno::site()->events()->triggerEvent(
                "user/logon", array(
                "user"   => $return,
                )
            );

            return $return;
        }

        /**
         * Reloads the user from the database and makes it the signed-in user: stored in the session, or on a stateless request held
         * in memory, which the session never learns of. Logs the user off instead when the email is blocked or the account is closed
         * or banned.
         *
         * @param  \Idno\Entities\User $user The user to refresh. A user without a record id is not found.
         * @return \Idno\Entities\User|false The refreshed user, or false when no such record exists or the user may not be signed in.
         */
        function refreshSessionUser(\Idno\Entities\User $user)
        {
            // (looked up by the record id: a stored public id is never the key of who is signed in)
            $user = $user->getID() ? User::getByID((string) $user->getID()) : false;
            if ($user instanceof User) {
                User::rememberById($user);

                if (\Idno\Core\Idno::site()->config()->emailIsBlocked($user->email) || $user->isClosed() || $user->isBanned()) {
                    // (an address that has been blocked, or an account that is being deleted: neither is let in by any road, a login, a signature, a token, a queued event)
                    $this->logUserOff();

                    return false;
                }

                if ($this->apiRequest) {
                    // A stateless request: the user is held in memory, and the session is not written.
                    $this->statelessUser = $user;

                    return $user;
                }

                // A user put into the session by this call (a plugin's login) carries their fingerprint with them: the
                // session would otherwise be ended at its next request.
                if (($_SESSION['user_id'] ?? null) !== $user->getID()) {
                    $_SESSION[self::PASSWORD_FINGERPRINT] = $this->passwordFingerprint($user);
                }
                $_SESSION['user_id'] = $user->getID();
                $this->user            = $user;

                return $user;
            }

            return false;
        }

        /**
         * Whether the browser session may go on as $user, once per request where the session's user is loaded: its
         * fingerprint is that of the user's password marker. A session with no fingerprint (made before sessions had one)
         * is given the current one, and stays. Costs no statement: the user is the one already loaded.
         *
         * @param  \Idno\Entities\User $user The member the session names
         * @return bool True when the session may go on, false when the password has changed since it was made
         */
        private function checkPasswordFingerprint(User $user)
        {
            $current = $this->passwordFingerprint($user);
            if (!isset($_SESSION[self::PASSWORD_FINGERPRINT]) || !is_string($_SESSION[self::PASSWORD_FINGERPRINT])) {
                // A session made before sessions had a fingerprint can only be told from one made after the password changed
                // when the user has no marker yet (no real change since): then it is adopted. A user who has a marker has
                // changed the password, and a session that cannot say it came after is ended.
                if ((string)$user->password_generation !== '') {
                    return false;
                }
                $_SESSION[self::PASSWORD_FINGERPRINT] = $current;

                return true;
            }

            return hash_equals($_SESSION[self::PASSWORD_FINGERPRINT], $current);
        }

        /**
         * Loads the session's member into this request, and refreshes the member when one is already loaded.
         *
         * The session names the member by record id only. A session whose member is blocked, closed or banned, or whose
         * password has changed since the session began, is ended, and the visitor gets a new anonymous session (with a message
         * about the password, when that was the reason).
         */
        function refreshCurrentSessionuser()
        {
            if (!$this->currentUser() && !empty($_SESSION['user_id'])) {
                // The session names the member by the record id and by nothing else: a session that holds only the old `user_uuid` key signs
                // nobody in, and neither does an id that names no record, or a record that is not a member.
                $held = is_string($_SESSION['user_id']) ? User::getByID($_SESSION['user_id']) : false;
                $this->user = $held instanceof User ? $held : false;
                if ($held && !$held instanceof User) {
                    unset($_SESSION['user_id']); // a record that is no member: later requests need not look it up again (a lookup that found nothing may be a database error, so that one leaves the session alone)
                }
                if ($this->user) {
                    User::rememberById($this->user);
                    if (\Idno\Core\Idno::site()->config()->emailIsBlocked($this->user->email) || $this->user->isClosed() || $this->user->isBanned()) {
                        $this->logUserOff();
                        $this->startNewSession(); // a session of the visitor's own, with a form token that later requests accept
                    } else if (!$this->checkPasswordFingerprint($this->user)) {
                        // The password was changed since this session was made: it is over, as a logout ends it, and the
                        // visitor is told on the page they land on.
                        $this->logUserOff();
                        $this->startNewSession();
                        $this->addMessage(\Idno\Core\Idno::site()->language()->_("Your password was changed, so you have been signed out here. Please sign in again."));
                    }
                }
            } else if ($this->isLoggedIn()) {
                $user = User::getByID((string) $this->currentUserId());
                if ($user instanceof User) {
                    $this->refreshSessionUser($user);
                } else {
                    $this->logUserOff();
                }
            }
        }

        /**
         * Sets whether this request is an API request.
         *
         * Deprecated: whether a request is an API request is a property of the request, and a stateless credential decides
         * it: call authenticateStatelessly() to authenticate a request by a credential of your own, or return the User from a
         * `user/auth/request` listener. This still sets the flag for the request (never the session), and logs one deprecation line.
         *
         * @deprecated
         * @param      boolean $is_api_request True to treat the request as an API request, false to treat it as a browser request
         */
        function setIsAPIRequest($is_api_request)
        {
            if (!$this->deprecationLogged) {
                $this->deprecationLogged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: Session::setIsAPIRequest() is deprecated; use Session::authenticateStatelessly() or return the User from a user/auth/request listener.');
            }
            $this->apiRequest = (bool)$is_api_request;

            // A plugin that logged a user on (or refreshed the session's user) before it called this meant that user to
            // authenticate the request: hold them in memory and put the session's user back as the browser had it, so that
            // no login is planted in the session and the request is that user or nobody.
            if ($this->apiRequest && empty($this->statelessUser)) {
                $held = $_SESSION['user_id'] ?? null;
                if (!empty($held) && $held !== $this->sessionUserAtAuth) {
                    $user = !empty($this->user) && $this->user->getID() === $held ? $this->user : (is_string($held) ? User::getByID($held) : false);
                    if ($user instanceof User) {
                        $this->statelessUser = $user;
                    }
                    if ($this->sessionUserAtAuth === null) {
                        unset($_SESSION['user_id']);
                    } else {
                        $_SESSION['user_id'] = $this->sessionUserAtAuth;
                    }
                    // The fingerprint belongs to the user the session holds, not to the one the plugin logged on.
                    if ($this->fingerprintAtAuth === null) {
                        unset($_SESSION[self::PASSWORD_FINGERPRINT]);
                    } else {
                        $_SESSION[self::PASSWORD_FINGERPRINT] = $this->fingerprintAtAuth;
                    }
                    $this->user = null;
                }
            }
        }

        /**
         * Is this request an API request: one that a stateless credential (a signed request, a bearer token, a
         * plugin's hook) authenticated, rather than the browser session? Such a request skips the form token.
         *
         * @return bool True when a stateless credential authenticated this request
         */
        function isAPIRequest()
        {
            return $this->apiRequest;
        }

        /**
         * Authenticates this request as $user by a stateless credential the caller has checked (a bearer token, a plugin's
         * own): the user is held in memory for the request, the request becomes an API request (no form token is asked of
         * it, account pages are closed to it, the user is never an administrator), and nothing is written to the session,
         * which the request's browser session (if it carried one) keeps unchanged. Triggers `user/auth/success` (with
         * `is api` true) when the user is held. A user who is blocked, closed or banned is not held, and the request stays an API
         * request with nobody signed in.
         *
         * @param \Idno\Entities\User $user The member the credential belongs to
         */
        public function authenticateStatelessly(\Idno\Entities\User $user): void
        {
            $this->apiRequest = true;
            $held = $this->refreshSessionUser($user);
            $this->endSessionStartedHere();
            if ($held) {
                \Idno\Core\Idno::site()->events()->triggerEvent(
                    "user/auth/success", array(
                    "user"   => $held,
                    "is api" => true,
                    ), $held
                );
            }
        }

        /**
         * Makes this request nobody's and an API request (it skips the form token), with no user: for a page that authenticates its own
         * state-changing requests by something other than the session, and must never act as the browser session's user. Call it before the page
         * is begun. The browser's session is let go of for the rest of the request: a session the request STARTED (it carried no cookie) is destroyed
         * here; one it CARRIED is released without being written (`session_abort()`); then `$_SESSION` and the user held in memory are emptied and the
         * session's cookie is taken off the response, so nothing later (a drawn page, an error page, a redirect, the form token, the messages) reads or
         * writes the browser's session, and a form token drawn afterwards is the process's own. `currentUser()` is nobody until `authenticateStatelessly()`, and so is Symfony Security's token.
         * Nothing is logged. (What the boot did before this call, authenticating the cookie's user and firing `user/auth/success` for it, is done.)
         */
        public function beginStatelessRequest(): void
        {
            if ($this->native()->isActive()) {
                if ($this->sessionStartedHere) {
                    $_SESSION = [];
                    $this->native()->destroy();
                } else {
                    $this->native()->abort();
                }
            }
            $_SESSION = [];
            $this->removeSessionCookie();
            $this->user          = null;
            $this->statelessUser = null;
            $this->apiRequest    = true;
            // Symfony Security knew the cookie's user too (the firewall stored it before the request reached a page): nobody is making this request there either.
            // The ONE switch, for a controller's page and a kept shell's.
            $container = Idno::container();
            if ($container->has('security.token_storage')) {
                $container->get('security.token_storage')->setToken(null);
            }
        }

        /**
         * Takes the session's own `Set-Cookie` line off the response PHP has queued (the other cookies stay).
         */
        private function removeSessionCookie(): void
        {
            $this->native()->removeCookieLine();
        }

        /**
         * Forgets any stateless authentication: the user held in memory and the API-request flag. The queue worker
         * handles many messages in one process, and none may see what an earlier one authenticated.
         */
        public function resetStatelessAuthentication(): void
        {
            $this->statelessUser = null;
            $this->apiRequest    = false;
        }

        /**
         * On a private site (a walled garden), turns away a visitor who is not signed in from every page that is not
         * registered as public: the page's `deniedContent()` answers (usually a sign-in page). Does nothing on a public site.
         */
        function publicGatekeeper()
        {

            if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
                if (!\Idno\Core\Idno::site()->session()->isLoggedOn()) {
                    $page = Idno::site()->currentPage();
                    if (!\Idno\Core\Idno::site()->routes()->isRoutePublic($page)) {
                        \Idno\Core\Idno::site()->currentPage()->deniedContent();
                    }
                }
            }
        }

    }

}
