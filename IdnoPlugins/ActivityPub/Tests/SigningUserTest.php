<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Tests;

use Tests\Support\PrivateSiteTestCase;

/**
 * Whose key signs the site's own requests for another server's actor when nobody is signed in (a delivery to an inbox, the queue). A server that
 * checks the signer fetches the signer's actor, so it has to be an actor this site still serves: a banned member's actor answers 410, the request
 * is refused, and then follows and replies are dropped for every member of the site. A site of the test's own.
 */
final class SigningUserTest extends PrivateSiteTestCase
{
    /**
     * Catches the signer being a banned member when the newest fifty members are all banned: the search looked only at the newest fifty, then
     * took the first of them.
     */
    public function testNoBannedMemberSignsEvenWhenTheNewestFiftyAreAllBanned(): void
    {
        $this->registerUser('alice');
        $this->addUser('bob');

        $signer = $this->runInSite(<<<'PHP'
        for ($i = 0; $i < 51; $i++) {
            $user = new \Idno\Entities\User();
            $user->handle = 'banned' . $i;
            $user->email = 'banned' . $i . '@example.com';
            $user->created = time() + 86400 + $i;
            $user->banned = time();
            $user->save(true);
        }
        $method = new \ReflectionMethod(\IdnoPlugins\ActivityPub\RemoteActor::class, 'getSigningUser');
        $method->setAccessible(true);
        $signer = $method->invoke(null);

        return $signer ? $signer->getHandle() : null;
        PHP);

        $this->assertContains($signer, ['alice', 'bob'], 'The signer is a member whose actor is still served.');
    }
}
