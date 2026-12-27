<?php

    /**
     * A person on another site that a member of this one follows, kept as a stub record (name, profile address and
     * so on). A remote user can never sign in. When they join this site, mutate() turns the stub into a local User
     * so the history stays attached.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /** A stub record for a person on another site, kept so the history attached to them survives if they later join here. */
    #[\Idno\Storage\Attribute\AsEntity('remote_user')]
    class RemoteUser extends \Idno\Entities\User implements Mutable
    {

        use Mutate;

        /**
         * Saves the stub record. Access checks are skipped by default, since the record belongs to no signed-in member.
         *
         * @param  bool $overrideAccess True (the default) to skip the check that the signed-in member may edit it
         * @return mixed What User::save() returns
         */
        public function save($overrideAccess = true)
        {
            // TODO: use a remote API to save to external sources if we have permission to
            // return false;

            // BUT for now, we still need to save some stub information in case we've just followed them
            return parent::save($overrideAccess);
        }

        /**
         * A remote user has no password here, so any password is wrong.
         *
         * @param  string $password Ignored
         * @return bool Always false
         */
        public function checkPassword($password)
        {
            return false; // Remote users can never log in
        }

        /**
         * The address of the person's profile on their own site. When none is stored, the address this site gave the stub record
         * (`/view/<id>`), or an empty string for a record that is not saved yet.
         *
         * @return string The profile address; an empty string when there is no stored address and the record is not saved
         */
        public function getURL()
        {

            // Remote users don't have a local profile, so we need to override the remote url
            if (!empty($this->url)) {
                return $this->url;
            }

            // (the address the site gave this record: a remote member with no address of its own is shown at it)
            return empty($this->_id) ? '' : \Idno\Core\Idno::site()->config()->getDisplayURL() . 'view/' . $this->_id;
        }

        /**
         * Sets the address of this person's profile on their own site.
         *
         * @param string $url The address of the profile page
         */
        public function setUrl($url)
        {
            $this->url = $url;
        }
    }

}

