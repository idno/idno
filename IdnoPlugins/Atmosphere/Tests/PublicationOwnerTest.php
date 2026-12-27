<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Tests;

use Tests\Support\PrivateSiteTestCase;

/**
 * Whose AT Protocol identity `/.well-known/site.standard.publication` names as the owner of the site's publication: a connected member who can still
 * sign in, never a banned one. A site of the test's own.
 */
final class PublicationOwnerTest extends PrivateSiteTestCase
{
    /** Enables the Atmosphere plugin on the test site and stores an AT Protocol session with this identity for the member. */
    private function connect(string $handle, string $did): void
    {
        $this->runInSite(
            '\Idno\Core\Idno::site()->plugins()->enable("Atmosphere");' . "\n"
            . '$user = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');' . "\n"
            . '\IdnoPlugins\Atmosphere\Main::saveATProtoSessionForUser($user, ["access_token" => "t", "did" => ' . $this->literal($did) . ']);'
        );
    }

    /** Bans the member on the test site, or lifts the ban when `$banned` is false. */
    private function ban(string $handle, bool $banned): void
    {
        $this->runInSite(
            '$user = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');' . "\n"
            . ($banned ? '$user->banned = time();' : '$user->unban();') . "\n"
            . '$user->save(true);'
        );
    }

    /**
     * Catches the site's publication being claimed in the name of a banned member, whose actor and sign-in are refused: with either of the two
     * banned in turn, the other is named, so it does not depend on which member is asked first.
     */
    public function testTheSitesPublicationIsNeverThatOfABannedMember(): void
    {
        $this->registerUser('alice');
        $this->addUser('bob');
        $this->connect('alice', 'did:plc:alice123');
        $this->connect('bob', 'did:plc:bob456');

        $this->ban('alice', true);
        $answer = $this->site()->request('GET', '.well-known/site.standard.publication');
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('did:plc:bob456', $answer->body);
        $this->assertStringNotContainsString('did:plc:alice123', $answer->body);

        $this->ban('alice', false);
        $this->ban('bob', true);
        $answer = $this->site()->request('GET', '.well-known/site.standard.publication');
        $this->assertStringContainsString('did:plc:alice123', $answer->body);
        $this->assertStringNotContainsString('did:plc:bob456', $answer->body);
    }
}
