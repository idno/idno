<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A post a member may not READ is the page of a post that is not there at its form and its save, whether or not they could edit it: not a 403 or a form,
 * which would tell them the post exists, and nothing is stored. The site is the permalink's (Bob's post that is private to him, a stranger asking for it:
 * Carol).
 */
final class ContentFormReadAccessTest extends PermalinkSiteCase
{
    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('ContentFormReadAccessTest records no answer.');
    }

    // Catches: another member given the form of (or a refusal about) a private post of Bob's, which tells them it exists
    public function testAMemberAtTheFormOfAPrivatePostOfAnotherMemberGetsTheMissingPageAndStoresNothing(): void
    {
        $this->seedPermalinkContent();
        $id = $this->runInSite('$bob = \Idno\Entities\User::getByHandle("bob"); $found = [];'
            . ' foreach (\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->find("entities", \Idno\Storage\Criteria::fromLegacyArray(["owner" => $bob->getUUID()]), 1000, 0) as $r) {'
        . ' if (($r["access"] ?? "") === $bob->getUUID() && str_ends_with((string) ($r["entity_subtype"] ?? ""), "Status")) { $found[] = $r["_id"]; } } return $found[0] ?? null;');
        $this->assertIsString($id, 'the site has a note private to Bob');
        $before = $this->entitiesFingerprint();

        $get = $this->site()->request('GET', '/status/edit/' . $id, $this->asViewer('member'));
        $this->assertSame(404, $get->status);
        $this->assertStringNotContainsString('name="body"', $get->body);

        $post = $this->site()->request('POST', '/status/edit/' . $id, $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => 'Carol takes it over', 'access' => 'PUBLIC']);
        $this->assertSame(404, $post->status);
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing was stored');

        $owner = $this->site()->request('GET', '/status/edit/' . $id, $this->asViewer('owner'));
        $this->assertSame(200, $owner->status, 'the post\'s own owner still has its form');
    }
}
