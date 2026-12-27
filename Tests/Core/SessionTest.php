<?php

namespace Tests\Core {

    /**
     * Test session handling code.
     */
    class SessionTest extends \Tests\IdnoTestCase
    {

        /**
         * Test user login/logout.
         * Primarily to test the session code in the DataConciege.
         */
        public function testLogInAndOut()
        {

            $user = $this->user();

            // Have we created a user?
            $this->assertIsObject($user);

            // Has logon reported ok?
            $this->assertIsObject(\Idno\Core\Idno::site()->session()->logUserOn($user), 'The user should have been logged on.');

            // Verify logon
            $this->assertEquals($_SESSION['user_id'], $user->getID(), 'The user we logged in should be the currently logged-in user.');
            $this->assertIsObject(\Idno\Core\Idno::site()->session()->currentUser(), 'After logging on, should have a complete user object.');

            //Verify logoff
            \Idno\Core\Idno::site()->session()->logUserOff();

            $this->assertArrayNotHasKey('user_id', $_SESSION, 'Once we log off, the user id should be missing from the session.');
            $this->assertIsNotObject(\Idno\Core\Idno::site()->session()->currentUser(), 'After logging off, site()->session()->currentuser() should not return an object.');
        }

        /** Signs out whoever the tests left signed in. */
        public static function tearDownAfterClass():void
        {
            \Idno\Core\Idno::site()->session()->logUserOff();
        }
    }

}
