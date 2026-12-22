<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * Signing in at the door of a private site (`walled_garden`): a visitor can reach the login page and sign in, and is refused the current-user page and
 * the logout; a member is answered as on an open site. Who reaches the home page and the login page is `PrivateSiteAccessTest`. The seeded site is
 * `SignInSiteCase`'s.
 */
final class PrivateSiteSignInTest extends SignInSiteCase
{
    protected const SHARED_SITE = true;

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PrivateSiteSignInTest records no answer.');
    }

    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    /** A private site whose login form refused a visitor, or let a wrong password through, would lock its members out or let anyone in. */
    public function testAVisitorOfAPrivateSiteCanSignInWithTheRightPasswordOnly(): void
    {
        $this->clearTheThrottle();
        $json = $this->site()->request('GET', '/session/login?_t=json');
        $this->assertSame(200, $json->status, 'the form of an app');
        $this->assertSame($this->baseUrl(), $json->json()['fwd']);

        [$cookie, $token] = $this->visitorSession();
        $wrong = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], ['__bTk' => $token, 'email' => 'bob', 'password' => 'not the password']);
        $this->assertSame(302, $wrong->status);
        $this->assertStringStartsWith($this->baseUrl() . 'session/login/?fwd=', (string) $wrong->header('Location'), 'back to the form');
        $this->assertSame(403, $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => self::sessionCookieOrNull($wrong) ?? $cookie])->status, 'still a visitor');

        $right = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], ['__bTk' => $token, 'email' => 'bob', 'password' => self::PASSWORD]);
        $this->assertSame(302, $right->status);
        $signedIn = self::sessionCookieOrNull($right) ?? $cookie;
        $then = $this->follow($right, $cookie);
        $this->assertSame(302, $then->status);
        $this->assertSame($this->baseUrl(), $then->header('Location'), 'on to the home page');
        $me = $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $signedIn]);
        $this->assertSame(200, $me->status);
        $this->assertSame('Bob Member', $me->json()['user']['displayName']);
        $this->clearTheThrottle();
    }

    /** The current-user page of a private site that answered a visitor would show who is signed in to someone who is not a member. */
    public function testAVisitorIsRefusedTheCurrentUserPageAndTheLogoutAndAMemberIsNot(): void
    {
        foreach (['/currentUser', '/currentUser?_t=json'] as $path) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(403, $answer->status, $path);
            $this->assertStringNotContainsString('Bob Member', $answer->body, $path);
            $this->assertStringNotContainsString('Ada Admin', $answer->body, $path);
        }
        [$cookie, $token] = $this->visitorSession();
        $this->assertSame(403, $this->site()->request('POST', '/session/logout', ['Cookie' => $cookie], ['__bTk' => $token])->status, 'a visitor\'s logout');

        $this->assertSame(200, $this->site()->request('GET', '/currentUser', $this->asViewer('owner'))->status, 'Bob\'s page');
        $byCookie = $this->site()->request('GET', '/currentUser?_t=json', $this->asViewer('owner'));
        $bySignature = $this->site()->request('GET', '/currentUser?_t=json', self::signedHeadersFor('bob', self::KEY_BOB, '/currentUser?_t=json'));
        foreach (['a session' => $byCookie, 'a signed request' => $bySignature] as $case => $answer) {
            $this->assertSame(200, $answer->status, $case);
            $this->assertSame('Bob Member', $answer->json()['user']['displayName'], $case);
        }
    }
}
