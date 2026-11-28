<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The one-off step that switches the HomepageTypes plugin on for a site that had chosen which content types its home page lists, on a site of the test's
 * own: when it runs, that it runs once, and that an administrator who switches the plugin off finds it stays off.
 */
final class HomepageTypesSwitchOnTest extends PrivateSiteTestCase
{
    use LogsIn;

    /** @return array<string, mixed> the stored settings document (reading it loads the site, which runs the step if the marker is not there) */
    private function stored(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return $document;
    }

    /**
     * Makes the stored settings those of a site as an earlier release left it: the choice stored (or none), no marker, and the plugin not enabled.
     *
     * @param array<int, string>|false $choice
     */
    private function leaveAsAnEarlierReleaseDid(array|false $choice): void
    {
        $choice = $this->literal(json_encode($choice, JSON_THROW_ON_ERROR));
        $this->runInSite(
            '$store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class); $document = $store->findLatest("config");'
            . ' unset($document["homepage_types_migrated"]); $document["default_feed_content"] = json_decode(' . $choice . ', true);'
            . ' $document["plugins"] = array_values(array_diff((array) ($document["plugins"] ?? []), ["HomepageTypes"])); $store->save("config", $document); return true;'
        );
    }

    /**
     * The step enables the plugin for a site that had chosen, once. In the order that matters to an administrator: the plugin is switched on when the site
     * next loads; the administrator switches it off on the plugins page; the site loads again and the plugin is still off, with the marker as it was.
     * Catches: a plugin an administrator switched off coming back at the next request, for ever.
     */
    public function testAPluginTheAdministratorSwitchedOffStaysOff(): void
    {
        $cookie = $this->registerUser('ada');
        $this->leaveAsAnEarlierReleaseDid(['statusupdates']);

        $this->assertSame(200, $this->site()->request('GET', '/')->status);
        $after = $this->stored();
        $this->assertContains('HomepageTypes', $after['plugins'], 'a site that had chosen gets the plugin');
        $this->assertSame(['statusupdates'], $after['default_feed_content'], 'and keeps its choice');
        $marker = $after['homepage_types_migrated'];
        $this->assertIsInt($marker);

        $page = $this->site()->request('GET', '/account/settings/', ['Cookie' => $cookie]);
        $token = self::formToken($page->body, '/account/settings/')['__bTk'] ?? '';
        $off = $this->site()->request('POST', '/admin/plugins/', ['Cookie' => $cookie], ['__bTk' => $token, 'plugin' => 'HomepageTypes', 'plugin_action' => 'uninstall']);
        $this->assertSame(['action' => 'uninstall', 'status' => true, 'message' => 'The plugin was disabled.'], $off->json());
        $this->assertNotContains('HomepageTypes', $this->stored()['plugins']);

        $this->assertSame(200, $this->site()->request('GET', '/')->status);
        $this->assertSame(200, $this->site()->request('GET', '/')->status);
        $later = $this->stored();
        $this->assertNotContains('HomepageTypes', $later['plugins'], 'the plugin is still off');
        $this->assertSame($marker, $later['homepage_types_migrated'], 'and the step did not run again');
    }

    /**
     * A site that never chose is given the marker and no plugin (a new site is one of them). Catches: every site having a plugin it has no use for.
     */
    public function testASiteThatNeverChoseGetsNoPlugin(): void
    {
        $this->registerUser('ada');
        $this->leaveAsAnEarlierReleaseDid(false);

        $this->assertSame(200, $this->site()->request('GET', '/')->status);

        $after = $this->stored();
        $this->assertNotContains('HomepageTypes', $after['plugins']);
        $this->assertIsInt($after['homepage_types_migrated']);
    }

    /**
     * A site whose server configuration bars the plugin is not given it, and gets the marker. Catches: the step enabling a plugin the server's
     * configuration turned off, which the plugins page would then refuse to switch either way.
     */
    public function testAPluginTheServerBarsIsNotEnabledAndTheMarkerIsWritten(): void
    {
        $this->registerUser('ada');

        $after = $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $document = $store->findLatest('config');
        unset($document['homepage_types_migrated']);
        $document['default_feed_content'] = ['statusupdates'];
        $store->save('config', $document);
        unset($config->config['homepage_types_migrated']);
        $config->ini_config['antiplugins'] = ['HomepageTypes'];
        $config->switchOnHomepageTypesOnce();

        return $store->findLatest('config');
        PHP);

        $this->assertNotContains('HomepageTypes', (array) $after['plugins']);
        $this->assertIsInt($after['homepage_types_migrated']);
    }
}
