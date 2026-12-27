<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use Idno\Security\CanWriteVoter;
use Idno\Security\SessionUser;
use Idno\Security\SitePermission;
use Idno\Security\SiteWriters;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * The voter that grants the account pages to a member the site lets write: it asks the site only about a signed-in member, and leaves every other attribute to the other voters.
 */
final class CanWriteVoterTest extends TestCase
{
    /**
     * Makes the voter over a site that answers as the test says, and counts how often the site is built.
     *
     * @param bool $mayWrite What the site answers for every member.
     * @param int $built Counts how often the voter asks for the site.
     *
     * @param list<string> $asked the uuids the site was asked about
     */
    private function voter(bool $mayWrite, array &$asked, int &$built): CanWriteVoter
    {
        return new CanWriteVoter(static function () use ($mayWrite, &$asked, &$built): SiteWriters {
            ++$built;

            return new class ($mayWrite, $asked) implements SiteWriters {
                /**
                 * Keeps the answer to give and the list to record the asked uuids in.
                 *
                 * @param list<string> $asked The uuids the site was asked about.
                 */
                public function __construct(private readonly bool $mayWrite, private array &$asked)
                {
                }

                /**
                 * Records the member asked about and answers as the test set.
                 *
                 * @return bool The test's answer.
                 */
                public function canWrite(string $uuid): bool
                {
                    $this->asked[] = $uuid;

                    return $this->mayWrite;
                }
            };
        });
    }

    /**
     * Makes a signed-in token for the member Bob.
     *
     * @return UsernamePasswordToken The token.
     */
    private function member(): UsernamePasswordToken
    {
        $user = new SessionUser('uuid-of-bob', 'bob', false);

        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    /**
     * Catches: a read-only member (or one a plugin vetoes through the site's `canWrite/site` event) reaching their settings, tools and following pages.
     */
    public function testAMemberAPluginForbidsToWriteIsRefusedTheAccountPages(): void
    {
        $asked = [];
        $built = 0;
        $voter = $this->voter(false, $asked, $built);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->member(), null, [SitePermission::WRITE]));
        $this->assertSame(['uuid-of-bob'], $asked, 'the site was asked about the signed-in member');
    }

    /**
     * Catches: the voter refusing every member, which would close the account pages to everyone.
     */
    public function testAMemberTheSiteAllowsToWriteIsGranted(): void
    {
        $asked = [];
        $built = 0;

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->voter(true, $asked, $built)->vote($this->member(), null, [SitePermission::WRITE]));
    }

    /**
     * Catches: the legacy application being built (the site's adapter fetched) for a visitor's request, which a visitor's refusal never needs.
     */
    public function testNobodyIsRefusedWithoutAskingTheSite(): void
    {
        $asked = [];
        $built = 0;
        $voter = $this->voter(true, $asked, $built);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), null, [SitePermission::WRITE]));
        $this->assertSame(0, $built, 'the site was not built');
        $this->assertSame([], $asked);
    }

    /**
     * Catches: the voter answering for a role, which would let it deny `ROLE_ADMIN` to an administrator.
     */
    public function testItLeavesEveryOtherAttributeToTheOtherVoters(): void
    {
        $asked = [];
        $built = 0;
        $voter = $this->voter(false, $asked, $built);

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->member(), null, ['ROLE_ADMIN']));
        $this->assertSame(0, $built);
    }
}
