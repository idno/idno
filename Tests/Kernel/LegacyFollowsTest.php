<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the follow bookmarklet asks the site (`Idno\Legacy\LegacyFollows`, except the fetch, which `RemoteFetchCallSitesTest` holds on mock clients), on a
 * site of the test's own with two members, each method against the legacy expression it wraps.
 */
final class LegacyFollowsTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $make = static function (string $handle, string $email): \Idno\Entities\User {
        $u = new \Idno\Entities\User();
        $u->handle = $handle;
        $u->email = $email;
        $u->setTitle(ucfirst($handle));
        $u->setPassword('a-made-up-current-password-1');
        $u->save(true);

        return $u;
    };
    $ada = $make('ada', 'ada@example.com');
    $bob = $make('bob', 'bob@example.com');
    $follows = new \Idno\Legacy\LegacyFollows();
    $site = \Idno\Core\Idno::site()->config()->url;
    PHP;

    /** Catches: the people a page marks up being read wrongly (a nested card missed, a relative address not made absolute) or a broken page being an error. */
    public function testTheItemsAPageDescribes(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $items = $follows->items('<div class="h-feed"><div class="h-card"><a class="p-name u-url" href="/me">Me</a></div></div>', 'https://friend.example/');

        return [
            'types' => array_column($items, 'type'),
            'child' => $items[0]['children'][0]['properties']['url'] ?? null,
            'nothing' => $follows->items('<p>no markup</p>', 'https://friend.example/'),
            'garbage' => is_array($follows->items('<<<>>> not html', 'https://friend.example/')),
        ];
        PHP);

        $this->assertSame([['h-feed']], $out['types']);
        $this->assertSame(['https://friend.example/me'], $out['child']);
        $this->assertSame([], $out['nothing']);
        $this->assertTrue($out['garbage']);
    }

    /** Catches: a member of this site not being found by the uuid or the profile address the card gives, or an unknown address being somebody. */
    public function testWhoTheSiteKnows(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        return [
            'uuid' => $follows->known($bob->getUUID())?->getUUID() === $bob->getUUID(),
            'profile' => $follows->known($site . 'profile/bob')?->getUUID() === $bob->getUUID(),
            'unknown' => $follows->known('https://nobody.example/'),
            'nobody here' => $follows->known($site . 'profile/nobody'),
        ];
        PHP);

        $this->assertSame(['uuid' => true, 'profile' => true, 'unknown' => null, 'nobody here' => null], $out);
    }

    /** Catches: an address of this site being taken for another site's, so a person of this site could be made from a posted form. */
    public function testWhichAddressesAreThisSites(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $host = (string) parse_url($site, PHP_URL_HOST);

        return [
            $follows->isOnThisSite($site . 'profile/nobody'),
            $follows->isOnThisSite('https://friend.example/'),
            $follows->isOnThisSite('javascript:alert(1)'),
            $follows->isOnThisSite('https://' . strtoupper($host) . '/profile/bob'),
            $follows->isOnThisSite('https://' . $host . './profile/bob'),
        ];
        PHP);

        $this->assertSame([true, false, false, true, true], $out);
    }

    /** Catches: a person of another site being stored with the wrong name, handle, email or address, or not being found again by that address. */
    public function testAPersonOfAnotherSiteIsStoredAndFoundAgain(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $person = $follows->createRemote('https://friend.example/', 'Remote Friend', 'rfriend', 'friend@example.com');
        $again = $follows->known('https://friend.example/');

        return [
            'class' => $person === null ? null : get_class($person),
            'name' => $follows->nameOf($person),
            'handle' => $person->getHandle(),
            'email' => (string) $person->email,
            'url' => $person->getURL(),
            'found' => $again !== null && $again->getUUID() === $person->getUUID(),
        ];
        PHP);

        $this->assertSame(['class' => \Idno\Entities\RemoteUser::class, 'name' => 'Remote Friend', 'handle' => 'rfriend', 'email' => 'friend@example.com', 'url' => 'https://friend.example/', 'found' => true], $out);
    }

    /** Catches: following a person twice adding them twice, or a follow that is not stored (the member would not see it after the next request). */
    public function testFollowingIsStoredAndSayingSoTwiceChangesNothing(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $first = $follows->follow($ada, $bob);
        $second = $follows->follow($ada, $bob);
        $stored = \Idno\Entities\User::getByHandle('ada');

        return [$first->name, $second->name, $stored->getFollowingIDs() === [$bob->getID()], array_keys($stored->getFollowingArray()) === [$bob->getID()]];
        PHP);

        $this->assertSame(['Followed', 'AlreadyFollowing', true, true], $out);
    }

    /**
     * Catches: a follow list the upgrade did not convert (a public id as the key, or people as values under number keys) making a member look as if they follow
     * someone, or stopping them from following that person for real.
     */
    public function testAListThatHoldsPublicIdsFollowsNoOneAndFollowingStillWorks(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $ada->following = [$bob->getUUID() => ['name' => 'Bob'], 0 => $bob->getUUID()];
        $ada->save(true);
        $answers = [$ada->isFollowing($bob), $ada->getFollowingIDs()];
        $answers[] = $follows->follow($ada, $bob)->name;
        $answers[] = $ada->isFollowing($bob);
        $ada->removeFollowing($bob);
        $answers[] = $ada->isFollowing($bob);

        return $answers;
        PHP);

        $this->assertSame([false, [], 'Followed', true, false], $out);
    }
}
