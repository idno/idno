<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Tests;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The plugin on a site of the test's own: a site that enabled it under its earlier name, what a member is told when their posts could not be
 * saved to their account, and who may change a connection.
 */
final class AtmosphereSiteTest extends PrivateSiteTestCase
{
    use LogsIn;

    private const PASSWORD = 'correct-horse-battery-9';

    /** A site whose stored plugin list still says StandardSiteSync has syncing and its public address without anyone enabling anything again. */
    public function testASiteThatEnabledItUnderItsEarlierNameStillHasIt(): void
    {
        $this->registerUser('alice');
        $this->runInSite(
            '$config = \Idno\Core\Idno::site()->config(); $config->config["plugins"] = ["StandardSiteSync"]; $config->save(); return true;'
        );

        $answer = $this->site()->request('GET', 'atmosphere/client-metadata.json');

        $this->assertSame(200, $answer->status, 'the plugin is loaded and serves its address: ' . substr($answer->body, 0, 300));
        $this->assertStringContainsString('"client_id"', $answer->body);
        $this->assertSame(
            ['Atmosphere'],
            $this->runInSite('return array_values(array_filter(\Idno\Core\Idno::site()->config()->plugins, fn ($p) => in_array($p, ["Atmosphere", "StandardSiteSync"], true)));'),
            'the administration page lists it under the name it has now, once'
        );
    }

    /** What a server answered when it refused a post is never printed as markup, and nothing secret is on the page. */
    public function testTheFailureNoticeIsPlainTextForAHostileAnswer(): void
    {
        $this->registerUser('alice');
        $hostile = '"><img src=x onerror=alert(1)><script>alert(2)</script>';
        $this->runInSite(
            '\Idno\Core\Idno::site()->plugins()->enable("Atmosphere"); \Idno\Core\Idno::site()->config()->atmosphere_enabled = true; \Idno\Core\Idno::site()->config()->save();'
            . ' $user = \Idno\Entities\User::getByHandle("alice");'
            . ' \IdnoPlugins\Atmosphere\Main::saveATProtoSessionForUser($user, ["access_token" => "secret-access-token", "refresh_token" => "secret-refresh", "did" => "did:plc:alice123", "pds" => "https://pds.example", "dpop_key" => "secret-dpop"]);'
            . ' $user = \Idno\Entities\User::getByHandle("alice"); $user->standardsitesync_failure = ["kind" => "failed", "detail" => ' . $this->literal($hostile) . ', "at" => time()]; $user->save(true); return true;'
        );

        $page = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $this->loginCookie('alice', self::PASSWORD)]);

        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('role="alert"', $page->body, 'a failed sync is announced');
        $this->assertStringNotContainsString('<img src=x', $page->body);
        $this->assertStringNotContainsString('<script>alert(2)', $page->body);
        $this->assertStringContainsString('&lt;script&gt;alert(2)', $page->body, 'what the server said is shown as text');
        foreach (['secret-access-token', 'secret-refresh', 'secret-dpop'] as $secret) {
            $this->assertStringNotContainsString($secret, $page->body);
        }
    }

    /** Disconnecting needs the form token and a signed-in member, and only ever ends the signed-in member's own connection. */
    public function testDisconnectingNeedsTheFormTokenAndOnlyEndsTheMembersOwnConnection(): void
    {
        $this->registerUser('alice');
        $this->addUser('bob', self::PASSWORD);
        $this->runInSite(
            '\Idno\Core\Idno::site()->plugins()->enable("Atmosphere"); \Idno\Core\Idno::site()->config()->atmosphere_enabled = true; \Idno\Core\Idno::site()->config()->save();'
            . ' foreach (["alice", "bob"] as $handle) { $user = \Idno\Entities\User::getByHandle($handle);'
            . ' \IdnoPlugins\Atmosphere\Main::saveATProtoSessionForUser($user, ["access_token" => "t", "did" => "did:plc:" . $handle]); } return true;'
        );
        $connected = fn (string $handle): bool => (bool) $this->runInSite(
            '$user = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return \IdnoPlugins\Atmosphere\Main::isUserConnected($user);'
        );
        $this->assertTrue($connected('alice') && $connected('bob'));

        $anonymous = $this->site()->request('POST', 'account/settings/atmosphere/disconnect/');
        $this->assertNotSame(200, $anonymous->status);
        $this->assertTrue($connected('alice'), 'nobody signed in ends a connection');

        $aliceCookie = $this->loginCookie('alice', self::PASSWORD);
        $noToken = $this->site()->request('POST', 'account/settings/atmosphere/disconnect/', ['Cookie' => $aliceCookie]);
        $this->assertNotSame(200, $noToken->status, 'no token, no success');
        $this->assertTrue($connected('alice'), 'a request without the form token ends nothing');

        $bobCookie = $this->loginCookie('bob', self::PASSWORD);
        $form = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $bobCookie]);
        $this->site()->request('POST', 'account/settings/atmosphere/disconnect/', ['Cookie' => $bobCookie], self::formToken($form->body, 'account/settings/atmosphere/disconnect/'));

        $this->assertFalse($connected('bob'), 'a member with the token ends their own connection');
        $this->assertTrue($connected('alice'), 'and not another member\'s');
    }

    /** An operator who barred StandardSiteSync in `config.ini` has Atmosphere barred: it is not loaded, and the plugins page shows it as barred. */
    public function testABarOnTheEarlierNameStillBarsThePlugin(): void
    {
        $this->registerUser('alice');

        $out = $this->runInSite(
            '$site = \Idno\Core\Idno::site(); $config = $site->config();'
            . ' $config->antiplugins = ["StandardSiteSync"]; $config->config["plugins"] = ["StandardSiteSync"]; $config->ini_config = ["antiplugins" => ["StandardSiteSync"]];'
            . ' $plugins = new \Idno\Core\Plugins(); $plugins->init();'
            . ' return ["loaded" => array_key_exists("Atmosphere", $plugins->plugins), "barred" => (new \Idno\Legacy\LegacyExtensions())->pluginIsBarred("Atmosphere")];'
        );

        $this->assertFalse($out['loaded'], 'the plugin the operator barred is not loaded');
        $this->assertTrue($out['barred'], 'and the plugins page knows it is barred');
    }

    /** A site that had syncing on under the earlier setting keeps it on after the upgrade, and a site that never did is offered nothing to connect. */
    public function testSyncingTurnedOnUnderTheEarlierSettingStaysOn(): void
    {
        $this->registerUser('alice');
        $cookie = $this->loginCookie('alice', self::PASSWORD);
        $this->runInSite('\Idno\Core\Idno::site()->plugins()->enable("Atmosphere"); return true;');

        $off = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $cookie]);
        $this->assertStringNotContainsString('name="handle"', $off->body, 'with nothing turned on there is nothing to connect');

        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->standardsitesync_enabled = true; $config->save(); return true;');
        $on = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $cookie]);

        $this->assertStringContainsString('name="handle"', $on->body, 'the member can connect');
    }

    /** A return from the member\'s server that carries the wrong state shows none of the words in its address and does not end a sign-in that is waiting. */
    public function testADeniedReturnWithoutTheStateShowsNoWordsFromTheAddress(): void
    {
        $this->registerUser('alice');
        $cookie = $this->loginCookie('alice', self::PASSWORD);
        $this->runInSite('\Idno\Core\Idno::site()->plugins()->enable("Atmosphere"); \Idno\Core\Idno::site()->config()->atmosphere_enabled = true; \Idno\Core\Idno::site()->config()->save(); return true;');

        $this->site()->request('GET', 'account/settings/atmosphere/callback/?error=access_denied&error_description=EVIL-WORDS-FROM-THE-ADDRESS&state=nothing', ['Cookie' => $cookie]);
        $page = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $cookie]);

        $this->assertStringNotContainsString('EVIL-WORDS-FROM-THE-ADDRESS', $page->body);
        $this->assertMatchesRegularExpression('~id="page-messages">\s*<div class="idno-message"~', $page->body, 'the refused return is answered with a message');
    }

    /** Catches: a member who types something that is no handle being told "Failed to start authentication" instead of what to fix. */
    public function testATextThatIsNoHandleIsAnsweredBeforeAnythingIsLookedUp(): void
    {
        $this->registerUser('alice');
        $cookie = $this->loginCookie('alice', self::PASSWORD);
        $this->runInSite('\Idno\Core\Idno::site()->plugins()->enable("Atmosphere"); \Idno\Core\Idno::site()->config()->atmosphere_enabled = true; \Idno\Core\Idno::site()->config()->save(); return true;');

        $form = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $cookie]);
        $this->site()->request('POST', 'account/settings/atmosphere/', ['Cookie' => $cookie], self::formToken($form->body, 'account/settings/atmosphere/') + ['action' => 'connect', 'handle' => 'not a handle']);
        $page = $this->site()->request('GET', 'account/settings/atmosphere/', ['Cookie' => $cookie]);

        $this->assertStringContainsString('not a valid AT Protocol handle', $page->body);
        $this->assertStringNotContainsString('Failed to start authentication', $page->body);
    }
}
