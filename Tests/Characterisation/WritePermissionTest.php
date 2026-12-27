<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * `#[IsGranted(SitePermission::WRITE)]`, the permission the account pages ask: a signed-in member the site lets write, as the legacy `createGatekeeper()`
 * asked. Over HTTP on `SitePageFixtureController::write()`.
 */
final class WritePermissionTest extends PrivateSiteTestCase
{
    use LogsIn;

    protected const SHARED_SITE = true;

    private const PATH = '/_test/site-page/write';

    /** Adds `bob`, who may write, and `rae`, who is read only. */
    protected function seedSharedSite(): void
    {
        $this->addUser('bob');
        $this->addUser('rae');
        $this->assertTrue($this->runInSite('$u = \Idno\Entities\User::getByHandle("rae"); $u->read_only = true; $u->save(true); return true;'));
    }

    /**
     * Catches: a member who may write being refused, and a visitor being let in to a page of the account settings.
     */
    public function testAMemberWhoMayWriteIsLetInAndAVisitorIsNot(): void
    {
        $member = $this->site()->request('GET', self::PATH, ['Cookie' => $this->loginCookie('bob', 'correct-horse-battery-9')]);
        $this->assertSame(200, $member->status);
        $this->assertTrue($member->json()['site_page']);

        $visitor = $this->site()->request('GET', self::PATH);
        $this->assertSame(403, $visitor->status);
        $this->assertStringContainsString('idno-gate', $visitor->body, 'the site\'s own 403 page, drawn by its template');
    }

    /**
     * Catches: a read-only member (a plugin's veto through `canWrite/site` takes the same road) reaching the pages where members change their settings, or
     * being answered with a bare Symfony error instead of the site's 403 page.
     */
    public function testAReadOnlyMemberIsRefusedWithTheSitesOwn403Page(): void
    {
        // (the helper that logs in checks the settings page opens, which is what a read-only member cannot do)
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $cookie], self::formToken($form->body, 'session/login') + ['email' => 'rae', 'password' => 'correct-horse-battery-9']);
        $this->assertSame(302, $login->status);
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;

        $answer = $this->site()->request('GET', self::PATH, ['Cookie' => $cookie]);

        $this->assertSame(403, $answer->status);
        $this->assertStringContainsString('idno-gate', $answer->body, 'the site\'s own 403 page, drawn by its template');
    }

    /**
     * Catches: the real account settings page (not the fixture) opening to a member the site says may not write, so that a read-only member can change
     * their own name, address and password.
     */
    public function testAReadOnlyMemberIsRefusedTheAccountSettingsPage(): void
    {
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $cookie], self::formToken($form->body, 'session/login') + ['email' => 'rae', 'password' => 'correct-horse-battery-9']);
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;

        $answer = $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie]);

        $this->assertSame(403, $answer->status);
    }
}
