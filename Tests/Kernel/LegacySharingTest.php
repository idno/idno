<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the share page asks the site (`Idno\Legacy\LegacySharing`), each method against the legacy expression it wraps, on a site of the test's own.
 * The fetch of a shared page that works is held by the characterisation test of the share page, over HTTP, against a stand-in server.
 */
final class LegacySharingTest extends PrivateSiteTestCase
{
    // Catches: the short address ignoring the site's `url/shorten` listeners (a shortener plugin), or a listener's non-text answer becoming the address
    public function testTheShortAddressIsWhatTheShortenListenersMake(): void
    {
        $answers = $this->runInSite(<<<'PHP'
        $site = \Idno\Core\Idno::site();
        $sharing = new \Idno\Legacy\LegacySharing();
        $before = $sharing->shortUrl('https://example.org/long/address');
        $site->events()->addListener('url/shorten', static function (\Idno\Core\Event $event): void {
            $event->setResponse('https://sho.rt/' . substr(md5((string) $event->response()), 0, 6));
        });
        $legacy = new \Idno\Core\Event();
        $legacy->setResponse('https://example.org/long/address');
        $site->events()->dispatch('url/shorten', $legacy);

        return [$before, $sharing->shortUrl('https://example.org/long/address'), $legacy->response()];
        PHP);

        $this->assertSame('https://example.org/long/address', $answers[0], 'with no listener the address is its own short form');
        $this->assertSame($answers[2], $answers[1]);
        $this->assertStringStartsWith('https://sho.rt/', $answers[1]);
    }

    // Catches: a kind of post with no content type opening a form, and the edit address differing from the content type's own
    public function testTheFormOfAKindOfPostIsTheRegisteredContentTypesEditAddress(): void
    {
        $answers = $this->runInSite(<<<'PHP'
        $sharing = new \Idno\Legacy\LegacySharing();
        $out = [];
        foreach (['note', 'reply', 'rsvp', 'bookmark', 'no-such-kind', ''] as $kind) {
            $registered = \Idno\Common\ContentType::getRegisteredForIndieWebPostType($kind);
            $out[$kind] = [$sharing->editUrlFor($kind), $registered ? $registered->getEditURL() : null];
        }

        return $out;
        PHP);

        foreach ($answers as $kind => [$mine, $legacy]) {
            $this->assertSame($legacy, $mine, (string) $kind);
        }
        $this->assertNotNull($answers['note'][0]);
        $this->assertNull($answers['no-such-kind'][0]);
    }

    // Catches: the member's own Twitter account being offered as someone to reply to, or a member with none breaking the page
    public function testTheMembersConnectedTwitterAccountsAreTheKeysOfTheirTwitterField(): void
    {
        $answers = $this->runInSite(<<<'PHP'
        $site = \Idno\Core\Idno::site();
        $sharing = new \Idno\Legacy\LegacySharing();
        $user = new \Idno\Entities\User();
        $user->handle = 'bob';
        $user->email = 'bob@example.com';
        $user->setTitle('Bob');
        $user->setPassword('correct-horse-battery-9');
        $user->save(true);
        $nobody = $sharing->twitterHandlesOfMember();
        $site->session()->logUserOn($user);
        $none = $sharing->twitterHandlesOfMember();
        $user->twitter = ['bobtweets' => ['token' => 'x'], 'other' => ['token' => 'y']];
        $user->save(true);
        $site->session()->logUserOn(\Idno\Entities\User::getByHandle('bob'));

        return [$nobody, $none, $sharing->twitterHandlesOfMember()];
        PHP);

        $this->assertSame([], $answers[0]);
        $this->assertSame([], $answers[1]);
        $this->assertSame(['bobtweets', 'other'], $answers[2]);
    }

    // Catches: a member's text that is no web address (a script, another scheme) being fetched for its microformats, or an error instead of a plain note
    public function testTextThatIsNoWebAddressIsANoteWithNoTargets(): void
    {
        $answers = $this->runInSite(<<<'PHP'
        $sharing = new \Idno\Legacy\LegacySharing();
        $out = [];
        foreach (['', 'not an address', 'javascript:alert(1)', 'ftp://example.org/x'] as $url) {
            $out[$url] = [$sharing->postTypeOf($url), $sharing->replyTargetsOf($url)];
        }

        return $out;
        PHP);

        foreach ($answers as $url => $answer) {
            $this->assertSame(['note', []], $answer, (string) $url);
        }
    }
}
