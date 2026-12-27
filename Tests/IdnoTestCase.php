<?php

namespace Tests {

    /** The base of the tests that run against the site in the same process: a regular member and an administrator made on first use, a way to act as either, and their removal after the class. */
    class IdnoTestCase extends \PHPUnit\Framework\TestCase
    {

        /// Admin user
        public static $testAdmin;

        /// Regular user
        public static $testUser;

        /**
         * Return a test user, creating it if necessary.
         *
         * @return \Idno\Entities\User The regular member (handle `testuser`), kept for later calls
         */
        protected function &user()
        {

            // Have we already got a user?
            if (static::$testUser) {
                return static::$testUser;
            }

            // Get a user (shouldn't happen)
            if ($user = \Idno\Entities\User::getByHandle('testuser')) {
                static::$testUser = $user;

                return $user;
            }

            // No user there, so create one
            $user = new \Idno\Entities\User();
            $user->handle = 'testuser';
            $user->email = 'hello@idno.co';
            $user->setPassword(md5(rand())); // Set password to something random to mitigate security holes if cleanup fails
            $user->setTitle('Test User');

            $user->save(true);

            static::$testUser = $user;

            return $user;
        }

        /**
         * Return an admin test user, creating it if necessary.
         *
         * @return \Idno\Entities\User The administrator (handle `testadmin`), kept for later calls
         */
        protected function &admin()
        {

            // Have we already got a user?
            if (static::$testAdmin) {
                return static::$testAdmin;
            }

            // Get a user (shouldn't happen)
            if ($user = \Idno\Entities\User::getByHandle('testadmin')) {
                static::$testAdmin = $user;

                return $user;
            }

            // No user there, so create one
            $user = new \Idno\Entities\User();
            $user->handle = 'testadmin';
            $user->email = 'hello@idno.co';
            $user->setPassword(md5(rand())); // Set password to something random to mitigate security holes if cleanup fails
            $user->setTitle('Test Admin User');
            $user->setAdmin(true);

            $user->save(true);

            static::$testAdmin = $user;

            return $user;
        }

        /**
         * Swap the currently logged in user.
         *
         * @param \Idno\Entities\User|null $user the member to sign in; null leaves no one signed in
         * @return \Idno\Entities\User|false The member who was signed in before the swap, or false when no one was
         */
        protected function swapUser($user)
        {

            $current = \Idno\Core\site()->session()->currentUser();
            \Idno\Core\site()->session()->logUserOff();
            // A test that handled a signed request in this process left the session marked as an API request, which is never an
            // administrator's: the member signed in here is signed in as a browser's
            \Idno\Core\site()->session()->resetStatelessAuthentication();

            if (!empty($user)) {
                \Idno\Core\site()->session()->logUserOn($user);
            }

            return $current;
        }


        /**
         * Set settings.
         */
        public static function setUpBeforeClass():void
        {
            \Idno\Core\Idno::site()->config()->hub = '';
        }

        /**
         * Clean up framework.
         */
        public static function tearDownAfterClass():void
        {
            // Delete users, if we've created some but forgot to clean up
            if (static::$testUser) {
                static::$testUser->delete();
                static::$testUser = false;
            }
            if (static::$testAdmin) {
                static::$testAdmin->delete();
                static::$testAdmin = false;
            }
            // The handles of the accounts the tests deleted are reserved: the site the tests share must not keep them back from the next class
            foreach (\Idno\Entities\ReservedHandle::page(1000, 0) as $one) {
                \Idno\Core\AccountRegistry::releaseHandle((string) $one->display);
            }
        }
    }

    // Backwards compatibility alias
    class_alias('Tests\IdnoTestCase', 'Tests\KnownTestCase');

}
