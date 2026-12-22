<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the account settings page asks the site (`Idno\Legacy\LegacyMemberSettings`), on a site of the test's own with two members, each method against the
 * legacy expression it wraps.
 */
final class LegacyMemberSettingsTest extends PrivateSiteTestCase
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
    $make('ada', 'ada@example.com');
    $bob = $make('bob', 'bob@example.com');
    $settings = new \Idno\Legacy\LegacyMemberSettings();
    PHP;

    /**
     * Catches: the page being given nobody, or somebody else, when it asks who is signed in; and what it is told of the account (the address, the
     * handle and the identity the throttle counts under) being anything but what is stored.
     */
    public function testWhoIsSignedInAndWhatTheAccountHolds(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        \Idno\Core\Idno::site()->session()->logUserOn($bob);
        $member = $settings->currentMember();

        return [
            'handle' => $settings->handleOf($member),
            'email' => $settings->emailOf($member),
            'id' => $settings->accountId($member) === (string) $bob->getID() && $settings->accountId($member) !== '',
        ];
        PHP);

        $this->assertSame(['handle' => 'bob', 'email' => 'bob@example.com', 'id' => true], $out);
    }

    /** Catches: the page being served to nobody as if somebody were there (a visitor is refused before it, so this is the guard). */
    public function testWithNobodySignedInThereIsNoMember(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        try {
            $settings->currentMember();

            return 'a member';
        } catch (\LogicException $e) {
            return 'refused';
        }
        PHP);

        $this->assertSame('refused', $out);
    }

    /** Catches: the current password being judged wrong when right (or right when wrong, or when empty), which would lock members out or let anyone in. */
    public function testTheCurrentPassword(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        return [
            'right' => $settings->checkPassword($bob, 'a-made-up-current-password-1'),
            'wrong' => $settings->checkPassword($bob, 'another-made-up-password-1'),
            'empty' => $settings->checkPassword($bob, ''),
        ];
        PHP);

        $this->assertSame(['right' => true, 'wrong' => false, 'empty' => false], $out);
    }

    /** Catches: an address a member has being offered to another member, and a free one being refused. */
    public function testWhetherAnAddressIsTaken(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        return ['taken' => $settings->emailTaken('ada@example.com'), 'free' => $settings->emailTaken('nobody@example.com')];
        PHP);

        $this->assertSame(['taken' => true, 'free' => false], $out);
    }

    /** Catches: a handle another member has, or one with odd characters, being offered as usable, and a free one being refused. */
    public function testWhetherAHandleIsUsable(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        return ['taken' => $settings->handleIsUsable('ada'), 'taken in capitals' => $settings->handleIsUsable(' ADA '), 'odd' => $settings->handleIsUsable('a b!'), 'empty' => $settings->handleIsUsable(''), 'free' => $settings->handleIsUsable('newcomer')];
        PHP);

        $this->assertSame(['taken' => false, 'taken in capitals' => false, 'odd' => false, 'empty' => false, 'free' => true], $out);
    }

    /** Catches: the site's password rule (a minimum length, the listeners' veto, the limit of what can be stored) not being the one asked. */
    public function testWhetherAPasswordIsStrongEnough(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        return [
            'short' => $settings->passwordIsStrong(str_repeat('a', \Idno\Security\Passwords::MIN_LENGTH - 1)),
            'long enough' => $settings->passwordIsStrong(str_repeat('a', \Idno\Security\Passwords::MIN_LENGTH)),
            'too long' => $settings->passwordIsStrong(str_repeat('a', 5000)),
        ];
        PHP);

        $this->assertSame(['short' => false, 'long enough' => true, 'too long' => false], $out);
    }

    /**
     * Catches: an empty value overwriting what the account holds, a value being dropped, the time zone not following the form (it is set whatever it is),
     * the new password not being the one that signs in, and nothing being stored before `save()`.
     */
    public function testApplyAssignsWhatIsGivenAndSaveStoresIt(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $settings->apply($bob, 'Bob Renamed', '', 'bob-new@example.com', 'a-made-up-new-password-9', 'Europe/London');
        $before = \Idno\Entities\User::getByHandle('bob');
        $beforeEmail = $before->email;
        $saved = $settings->save($bob);
        $after = \Idno\Entities\User::getByHandle('bob');
        $stored = [
            'title' => $after->getTitle(),
            'handle' => $after->getHandle(),
            'email' => $after->email,
            'timezone' => $after->timezone,
            'new password' => $after->checkPassword('a-made-up-new-password-9'),
            'old password' => $after->checkPassword('a-made-up-current-password-1'),
        ];
        $settings->apply($after, '', '', '', '', '');
        $settings->save($after);
        $last = \Idno\Entities\User::getByHandle('bob');

        return $stored + [
            'not stored before save' => $beforeEmail,
            'saved' => $saved,
            'empty values keep' => [$last->getTitle(), $last->email, $last->checkPassword('a-made-up-new-password-9')],
            'empty timezone sets' => $last->timezone,
        ];
        PHP);

        $this->assertSame([
            'title' => 'Bob Renamed',
            'handle' => 'bob',
            'email' => 'bob-new@example.com',
            'timezone' => 'Europe/London',
            'new password' => true,
            'old password' => false,
            'not stored before save' => 'bob@example.com',
            'saved' => true,
            'empty values keep' => ['Bob Renamed', 'bob-new@example.com', true],
            'empty timezone sets' => '',
        ], $out);
    }

    /** Catches: a new handle not being assigned, or one that is taken or has odd characters replacing the member's. */
    public function testApplyTakesAFreeHandleAndRefusesATakenOne(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $settings->apply($bob, '', 'ada', '', '', '');
        $taken = $bob->getHandle();
        $settings->apply($bob, '', 'robert', '', '', '');

        return [$taken, $bob->getHandle()];
        PHP);

        $this->assertSame(['bob', 'robert'], $out);
    }

    /**
     * Catches: the tools page giving a member no key, or another member's, a member with none being shown an empty key (one is made and stored), a closed
     * account being given a key, and the key shown not being the stored one.
     */
    public function testTheApiKeyIsTheStoredOneMadeWhenThereIsNone(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $made = $settings->apiKeyForToolsPage($bob);
        $stored = \Idno\Entities\User::getByHandle('bob')->apikey;
        $again = $settings->apiKeyForToolsPage(\Idno\Entities\User::getByHandle('bob'));
        $ada = \Idno\Entities\User::getByHandle('ada');
        $adas = $settings->apiKeyForToolsPage($ada);
        $ada->account_closed = time();

        return ['made' => $made !== '', 'stored' => $stored === $made, 'again' => $again === $made, 'other member' => $made !== $adas && $adas !== '', 'closed' => $settings->apiKeyForToolsPage($ada)];
        PHP);

        $this->assertSame(['made' => true, 'stored' => true, 'again' => true, 'other member' => true, 'closed' => ''], $out);
    }

    /** Catches: "revoke" leaving the old key working (it must be replaced and stored), or leaving the member with no key. */
    public function testRevokingMakesANewStoredKey(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $old = $settings->apiKeyForToolsPage($bob);
        $settings->revokeApiKey($bob);
        $new = \Idno\Entities\User::getByHandle('bob')->apikey;

        return ['replaced' => $new !== $old, 'there is one' => is_string($new) && $new !== ''];
        PHP);

        $this->assertSame(['replaced' => true, 'there is one' => true], $out);
    }
}
