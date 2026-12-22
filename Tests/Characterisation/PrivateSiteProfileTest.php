<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A member's profile on a private site (`walled_garden`): a visitor is refused whatever the account, there or not, and whatever form is asked
 * for; a member is answered as on an open site; and the site hands no member's actor to anyone. The seeded content is `PermalinkSiteCase`'s.
 */
final class PrivateSiteProfileTest extends ProfileSiteCase
{
    protected const SHARED_SITE = true;

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PrivateSiteProfileTest records no answer.');
    }

    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    protected function seedSharedSite(): void
    {
        $this->seedProfiles();
    }

    /** A private site that answered differently for a handle that is taken would tell a visitor who its members are. */
    public function testAVisitorIsRefusedEveryProfileThereOrNotInEveryForm(): void
    {
        foreach (['/profile/ada', '/profile/bob', '/profile/ada/all', '/profile/ada?offset=10', '/profile/nobody-has-this-handle'] as $address) {
            foreach (['html', 'json', 'markdown', 'rss', 'accept-activitypub'] as $form) {
                if (str_contains($address, '?') && $form !== 'html') {
                    continue;
                }
                [$path, $headers] = self::form($address, $form);
                $answer = $this->site()->request('GET', $path, $headers);
                $this->assertSame(403, $answer->status, $address . ' as ' . $form);
                $this->assertStringNotContainsString('Ada', $answer->body, $address . ' as ' . $form);
                $this->assertStringNotContainsString('Bob', $answer->body, $address . ' as ' . $form);
            }
        }
        $this->assertSame(403, $this->site()->request('HEAD', '/profile/ada')->status, 'a HEAD is refused as a GET is');
        $this->assertSame(403, $this->site()->request('GET', '/profile/ada', ['X-Requested-With' => 'XMLHttpRequest'])->status, 'a script is refused as a page is');
    }

    /** The wall keeps visitors out; it does not hide members from each other. */
    public function testAMemberReadsAProfileAndIsToldWhenThereIsNone(): void
    {
        foreach (['member', 'owner', 'admin'] as $viewer) {
            foreach (['/profile/ada' => 'html', '/profile/bob' => 'html', '/profile/ada/all' => 'html'] as $address => $form) {
                $this->assertSame(200, $this->site()->request('GET', $address, $this->asViewer($viewer))->status, $viewer . ' ' . $address);
            }
        }
        foreach (['json', 'markdown'] as $form) {
            [$path, $headers] = self::form('/profile/ada', $form);
            $this->assertSame(200, $this->site()->request('GET', $path, $this->asViewer('member', $headers))->status, $form);
        }
        foreach (['html', 'json'] as $form) {
            [$path, $headers] = self::form('/profile/nobody-has-this-handle', $form);
            $this->assertSame(404, $this->site()->request('GET', $path, $this->asViewer('member', $headers))->status, $form);
        }
    }

    /** A private site hands no member's actor to anyone, a signed-in member included: the answer is the 406 of a page with no ActivityPub form. */
    public function testAMemberAsksAPrivateSitesProfileAsActivityPub(): void
    {
        [$path, $headers] = self::form('/profile/ada', 'accept-activitypub');
        $answer = $this->site()->request('GET', $path, $this->asViewer('member', $headers));

        $this->assertSame(406, $answer->status);
        $this->assertStringNotContainsString('"inbox"', $answer->body);
    }

    /** A private site names no member to another server: the actor address answers 404 to a visitor and a member alike. */
    public function testTheActorAddressOfAPrivateSiteIsA404ToEveryone(): void
    {
        foreach (['visitor', 'member'] as $viewer) {
            foreach (['as ActivityPub' => ['Accept' => 'application/activity+json'], 'as HTML' => ['Accept' => 'text/html']] as $form => $headers) {
                $answer = $this->site()->request('GET', '/actor/ada', $this->asViewer($viewer, $headers));

                $this->assertSame(404, $answer->status, $viewer . ' ' . $form);
                $this->assertStringNotContainsString('"inbox"', $answer->body, $viewer . ' ' . $form);
            }
        }
    }
}
