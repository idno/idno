<?php

    /**
     * Site invitation representation
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    use Idno\Core\Email;

    /**
     * An invitation lets the person at one email address create an account, as a member or as an administrator,
     * until it expires, once. The role is stored here and nowhere else: neither the link nor the registration form
     * says what the new account will be.
     *
     * Invitations are for administrators only: their access is a value no access group matches, canRead() and
     * canEdit() are true for administrators alone, and nothing of them is serialised. The registration page, which a
     * visitor uses, looks them up through unrestricted().
     */
    #[\Idno\Storage\Attribute\AsEntity('invitation')]
    #[\Idno\Storage\Attribute\IndexedField('email')]
    #[\Idno\Storage\Attribute\IndexedField('code')]
    class Invitation extends \Idno\Common\Entity
    {

        /** The role of an account made from an ordinary invitation */
        const ROLE_MEMBER = 'member';
        /** The role of an account made from an administrator's invitation */
        const ROLE_ADMIN  = 'admin';

        /** Days an invitation can be used for, unless the invitation_lifetime_days setting says otherwise */
        const LIFETIME_DAYS = 14;

        /** The most addresses one submission of the invite form may hold */
        const MAX_PER_BATCH = 50;

        /** @var string Why the last send() failed, in plain words for an administrator */
        public $sendError = '';

        /**
         * Makes a new invitation with a fresh code. Set the address and role, then save() it and send() it.
         */
        function __construct()
        {
            $this->generateCode();

            parent::__construct();
        }

        /**
         * Replaces the invitation's code with a new one: 64 hex characters from the system's source of
         * randomness. Shorter codes issued before stay valid. Any link sent with the old code stops working once the
         * invitation is saved.
         */
        function generateCode()
        {
            $token = new \Idno\Core\TokenProvider();

            $this->code = $token->generateHexToken(32);
        }

        /**
         * Invitations are for administrators only: the code is a credential. Their access is a value no
         * access group matches, and canRead() and canEdit() are true for administrators alone. Registration,
         * which a visitor uses, looks them up through unrestricted().
         */
        const ACCESS = 'INVITATION';

        /**
         * Saves the invitation as an administrators-only record, and gives it an expiry date (the invitation lifetime from now) when it has none.
         *
         * @param  bool $overrideAccess True to skip the check that the signed-in member may edit it
         * @return mixed What Entity::save() returns
         */
        function save($overrideAccess = false)
        {
            $this->access = self::ACCESS;
            if (empty($this->expires)) {
                $this->expires = time() + static::lifetimeDays() * 86400;
            }

            return parent::save($overrideAccess);
        }

        /**
         * Only an administrator may read an invitation, whether the member is given or is the signed-in one.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when that member (or the signed-in one) is an administrator
         */
        function canRead($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Only an administrator may change or delete an invitation.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when that member (or the signed-in one) is an administrator
         */
        function canEdit($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Is the member (or the signed-in member) an administrator?
         *
         * @param  string $user_id The member's record id (optional: the signed-in member)
         * @return bool True when the member is an administrator; false for no one signed in or a member who is not one
         */
        protected static function isAdministrator($user_id = '')
        {
            $session = \Idno\Core\Idno::site()->session();
            if (empty($user_id)) {
                return $session->isLoggedOn() && $session->currentUser()->isAdmin();
            }
            $user = User::getByIdCached($user_id);

            return $user && $user->isAdmin();
        }

        /**
         * An invitation is no content: it is never federated, never in a feed, never titled.
         *
         * @return false Always false: an invitation has no object type
         */
        function getActivityStreamsObjectType()
        {
            return false;
        }

        /**
         * An invitation has no title.
         *
         * @return string Always empty
         */
        function getTitle()
        {
            return '';
        }

        /**
         * An invitation has no description.
         *
         * @return string Always empty
         */
        function getDescription()
        {
            return '';
        }

        /**
         * An invitation has no page of its own, so its address is the administrators' Users page.
         *
         * @return string The address of the admin users page
         */
        function getURL()
        {
            return \Idno\Core\Idno::site()->config()->getURL() . 'admin/users';
        }

        /**
         * Invitations stored before they were administrators' alone have the access of any post. Make this one
         * an administrators' invitation (a listing then no longer returns it to anyone else).
         */
        private function protect(): void
        {
            if ($this->access !== self::ACCESS) {
                $this->access = self::ACCESS;
                parent::save(true);
            }
        }

        /**
         * Every invitation (up to 1000), newest first, for an administrator's list. Any found with a looser access setting from an earlier version
         * are made administrators-only as they are read.
         *
         * @return Invitation[] The invitations, newest first; empty when there are none
         */
        static function all()
        {
            $found = static::unrestricted(static fn () => static::get([], [], 1000));
            $found = is_array($found) ? $found : [];
            foreach ($found as $invitation) {
                $invitation->protect();
            }

            return $found;
        }

        /**
         * Nothing of an invitation is serialised: its code is a credential.
         *
         * @return array An empty array
         */
        public function jsonSerialize(): mixed
        {
            return [];
        }

        /**
         * Run a lookup or a change of invitations whoever is asking: the registration page works for a
         * visitor, who can read no invitation.
         *
         * @param  callable $work The lookup or change to run, with no access checks on the database while it runs
         * @return mixed What $work returns
         */
        static function unrestricted(callable $work)
        {
            $db     = \Idno\Core\Idno::site()->db();
            $before = $db->getIgnoreAccess();
            $db->setIgnoreAccess(true);
            try {
                return $work();
            } finally {
                $db->setIgnoreAccess($before);
            }
        }

        /**
         * Days a new invitation can be used for: the invitation_lifetime_days setting, or 14 when it is not a positive number.
         *
         * @return int The number of days
         */
        static function lifetimeDays()
        {
            $days = (int) \Idno\Core\Idno::site()->config()->invitation_lifetime_days;

            return $days > 0 ? $days : self::LIFETIME_DAYS;
        }

        /**
         * An email address as invitations store and compare it
         *
         * @param  mixed $email The address as typed
         * @return string The address trimmed and in lower case, or an empty string when $email is not text
         */
        static function normalizeEmail($email)
        {
            return is_string($email) ? strtolower(trim($email)) : '';
        }

        /**
         * The email addresses in what an administrator typed: separated by spaces, new lines, commas or
         * semicolons, "Name <address>" accepted.
         *
         * @param  mixed $text What the administrator typed (a value that is not text counts as empty)
         * @return array[] The valid addresses (lower case, each once) and the pieces that are not addresses
         */
        static function parseAddresses($text)
        {
            $valid   = [];
            $invalid = [];
            foreach (preg_split('/[\s,;]+/', is_string($text) ? $text : '', -1, PREG_SPLIT_NO_EMPTY) as $piece) {
                if (strpos($piece, '@') === false) {
                    continue; // A word of a name
                }
                $address = static::normalizeEmail(trim($piece, "<>\"'()"));
                if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    $valid[$address] = $address;
                } else {
                    $invalid[] = $piece;
                }
            }

            return [array_values($valid), $invalid];
        }

        /**
         * Every invitation to an email address (none for a value that is not text), found by the address as typed and in lower case.
         * Each is made administrators-only if it was stored with a looser access setting.
         *
         * @param  mixed $email The address to look for
         * @return Invitation[] The invitations to that address; empty when there are none or $email is not text
         */
        static function allForEmail($email)
        {
            if (!is_string($email) || trim($email) === '') {
                return [];
            }
            $found = [];
            // Invitations stored before the address was lower-cased have it as it was typed
            foreach (array_unique([static::normalizeEmail($email), trim($email)]) as $address) {
                $rows = static::unrestricted(
                    function () use ($address) {
                        return \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), array('email' => $address), null, 100);
                    }
                );
                foreach (is_array($rows) ? $rows : [] as $row) {
                    $found[(string) $row->getID()] = $row;
                }
            }
            $found = array_values($found);
            foreach ($found as $row) {
                $row->protect();
            }

            return $found;
        }

        /**
         * Gets the first invitation to an email address, whether or not it is still valid.
         *
         * @param  mixed $email The address to look for
         * @return Invitation|false False when there is none
         */
        static function getByEmail($email)
        {
            $found = static::allForEmail($email);

            return $found ? $found[0] : false;
        }

        /**
         * Look an invitation up by the address and the code of its link. Both must be text, and the code is compared
         * with every invitation to the address, in constant time, never as a condition of the lookup.
         *
         * @param  mixed $email The address from the link
         * @param  mixed $code  The code from the link
         * @return array 'invitation' (Invitation|null: set only when it can be used) and 'problem': '' when it can be
         *               used, 'expired' when it is too old, 'invalid' when there is no such invitation (never made,
         *               used, or withdrawn). A wrong code is always 'invalid', so only whoever holds the right code
         *               learns anything about an address.
         */
        static function check($email, $code)
        {
            $match = null;
            if (is_string($code) && $code !== '') {
                foreach (static::allForEmail($email) as $invitation) {
                    if (is_string($invitation->code) && hash_equals($invitation->code, $code)) {
                        $match = $invitation;
                    }
                }
            }
            if (!$match) {
                return ['invitation' => null, 'problem' => 'invalid'];
            }
            if ($match->isExpired()) {
                return ['invitation' => null, 'problem' => 'expired'];
            }

            return ['invitation' => $match, 'problem' => ''];
        }

        /**
         * Finds the usable invitation for an email address and code.
         *
         * @param  mixed $email The address from the link
         * @param  mixed $code  The code from the link
         * @return \Idno\Entities\Invitation|false False when there is none, the code is wrong, or the invitation has expired (use check() to tell those apart)
         */
        static function validate($email, $code)
        {
            $check = static::check($email, $code);

            return $check['invitation'] ?: false;
        }

        /**
         * The same as validate().
         *
         * @param  mixed $email The address from the link
         * @param  mixed $code  The code from the link
         * @return Invitation|false The invitation, or false when there is none, the code is wrong, or it has expired
         */
        static function getByEmailAndCode($email, $code)
        {
            return static::validate($email, $code);
        }

        /**
         * Use this invitation up, once. It is read again (an administrator may have withdrawn it, or sent it again
         * with a new code, since the page looked) and then CLAIMED: one conditional delete that only one caller can
         * win, so of two registrations that arrive with the same link exactly one is told yes. A claim does not run
         * the entity's delete events: an invitation is no content.
         *
         * @return bool Was it still there, with this code and in time, to be used by this call?
         */
        function consume()
        {
            $id   = $this->getID();
            $code = (string) $this->code;
            $role = $invited_by = null;

            $claimed = (bool) static::unrestricted(
                static function () use ($id, $code, &$role, &$invited_by) {
                    $fresh = Invitation::getByID($id);
                    if (!($fresh instanceof Invitation) || $fresh->isExpired() || !hash_equals((string) $fresh->code, $code)) {
                        return false;
                    }
                    $role       = $fresh->role;
                    $invited_by = $fresh->invited_by;

                    return \Idno\Core\Idno::site()->db()->claimRecord($id, $fresh->getCollection());
                }
            );
            if ($claimed) {
                // What the record said when it was read again just before the claim, which is later than when the page looked (an administrator may
                // have changed it since). On MySQL the read is a snapshot, so a change made in the milliseconds between the read and the claim is not seen:
                // the invitation was issued as that role by an administrator all the same
                $this->role       = $role;
                $this->invited_by = $invited_by;
            }

            return $claimed;
        }

        /**
         * When this invitation stops working (a timestamp). Invitations made before they expired count from the day
         * they were made.
         *
         * @return int The Unix timestamp when it stops working
         */
        function getExpiry()
        {
            if (!empty($this->expires)) {
                return (int) $this->expires;
            }

            return (int) $this->created + static::lifetimeDays() * 86400;
        }

        /**
         * Has the invitation's time run out?
         *
         * @return bool True when its expiry time has passed
         */
        function isExpired()
        {
            return $this->getExpiry() < time();
        }

        /**
         * Give the invitation its full time again, and a new code if the old one had expired (a link that was refused
         * stays refused: only the new mail works). The caller saves it.
         */
        function renew()
        {
            if ($this->isExpired()) {
                $this->generateCode();
            }
            $this->expires = time() + static::lifetimeDays() * 86400;
        }

        /**
         * The role the invited person will get.
         *
         * @return string ROLE_MEMBER or ROLE_ADMIN: anything stored that is not 'admin' is a member's
         */
        function getRole()
        {
            return $this->role === self::ROLE_ADMIN ? self::ROLE_ADMIN : self::ROLE_MEMBER;
        }

        /**
         * Sets the role. A DIFFERENT role on a stored invitation is a new code: a link already sent (and kept in a mail, a history, a log) must never
         * become the link of another role, an administrator's least of all. An invitation that was never saved has had no link sent, so it keeps its code.
         *
         * @param string $role ROLE_ADMIN, or anything else for ROLE_MEMBER
         */
        function setRole($role)
        {
            $role = $role === self::ROLE_ADMIN ? self::ROLE_ADMIN : self::ROLE_MEMBER;
            if ($role !== $this->getRole() && !empty($this->_id)) {
                $this->generateCode();
            }
            $this->role = $role;
        }

        /**
         * Is it stored as an administrator's invitation?
         *
         * @return bool True when the invitation's role is administrator
         */
        function isForAdministrator()
        {
            return $this->getRole() === self::ROLE_ADMIN;
        }

        /**
         * Does using it make an administrator? Only if it is stored as an administrator's and the member who sent it
         * is still an administrator whose account is not being deleted: an invitation is issued by an administrator, so one whose sender has since lost
         * their rights (or their account) is a member's.
         *
         * @return bool True when using the invitation makes an administrator
         */
        function makesAnAdministrator()
        {
            if (!$this->isForAdministrator() || !is_string($this->invited_by) || $this->invited_by === '') {
                return false;
            }
            $inviter = User::getByID($this->invited_by);

            // (an administrator whose account is being deleted makes no administrators: it is closed)
            return $inviter instanceof User && !empty($inviter->admin) && !$inviter->isClosed() && !$inviter->isBanned();
        }

        /**
         * The name of the administrator who made the invitation, as plain text
         *
         * @return string The administrator's name; empty when none is stored
         */
        function getInviterName()
        {
            return is_string($this->inviter_name) ? $this->inviter_name : '';
        }

        /**
         * The address the invited person opens to join, on the site's configured address (Email::siteAddress(): a link in a mail never follows the request)
         *
         * @return string The registration address with the invited email address and the code in its query
         */
        function getLink()
        {
            return Email::siteAddress() . 'account/register/?email=' . urlencode((string) $this->email) . '&code=' . urlencode((string) $this->code);
        }

        /**
         * Email the invitation to its address. The invitation must have been saved.
         *
         * @return bool Did the mail server take it? If not, $sendError says why.
         */
        function send()
        {
            $this->sendError = '';
            $message         = new Email();
            $message->addTo((string) $this->email);
            $message->setBodyFromTemplate(
                'account/invite', [
                    'email'    => (string) $this->email,
                    'code'     => (string) $this->code,
                    'link'     => $this->getLink(),
                    'inviter'  => $this->getInviterName(),
                    'is_admin' => $this->isForAdministrator(),
                    'expires'  => $this->getExpiry(),
                ]
            );
            $inviter_email = (string) $this->inviter_email;
            if ($inviter_email !== '' && filter_var($inviter_email, FILTER_VALIDATE_EMAIL)) {
                $message->setReplyTo($inviter_email);
            }
            $sent = $message->send() > 0;
            $this->sendError = $sent ? '' : $message->explanation();
            // For the administrators' list: when it was last mailed, or that the mail failed
            if ($sent) {
                $this->last_sent = time();
            }
            $this->send_failed = !$sent;
            $this->save();

            return $sent;
        }

        /**
         * Addresses the invitation to an email address, records who sent it (the signed-in member), saves it and mails it.
         *
         * @param  string $email      The address to invite (stored in lower case)
         * @param  string $from_email If set, the address replies to the mail go to
         * @return bool|int 1 when the mail was sent, 0 when it was not (see $sendError), false when the address is not valid
         */
        function sendToEmail($email, $from_email = '')
        {
            if ($this->associateWithEmail($email)) {
                $inviter = \Idno\Core\Idno::site()->session()->currentUser();
                if ($inviter) {
                    $this->inviter_name = $inviter->getTitle();
                    $this->invited_by   = $inviter->getID();
                }
                if (!empty($from_email)) {
                    $this->inviter_email = $from_email;
                }
                $this->save();

                return $this->send() ? 1 : 0;
            }

            return false;
        }

        /**
         * Associates this invitation with a particular email address (stored lower case); returns false if the
         * address is invalid
         *
         * @param  mixed $email The address to invite
         * @return bool True when the address is valid and was set on the invitation
         */
        function associateWithEmail($email)
        {
            $email = static::normalizeEmail($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->email = $email;

                return true;
            }

            return false;
        }
    }

}
