<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Config\BootConfig;
use Idno\Core\Config;
use Idno\Upgrade\HomepageTypesPlugin;
use Idno\Upgrade\LegacyPagesPlugin;
use PHPUnit\Framework\TestCase;

/**
 * A site carried over from 1.x runs every plugin it ran before, and the plugins the upgrade switches on, whatever its stored list and its boot
 * configuration's lists are. Each case compares the plugins Idno\Core\Config loads from the settings before and after the upgrade's change.
 */
final class StoredPluginsTest extends TestCase
{
    /**
     * The plugins Config runs with these stored settings and this boot configuration: Config::init() (the defaults), then what Config::load() does
     * with the stored document it reads from the database, then the boot configuration over them (Config::loadIniFiles()).
     *
     * @param array<string, mixed> $stored The stored settings document
     * @param array<string, mixed> $boot The boot configuration
     *
     * @return list<string> The names of the plugins the site runs
     */
    private static function running(array $stored, array $boot): array
    {
        $config = new Config(new BootConfig($boot, false));
        $config->config = array_replace_recursive($config->config, $stored);
        if (!empty($stored['plugins'])) {
            $config->config['plugins'] = $stored['plugins'];
        }
        $config->loadIniFiles();

        return array_values(array_unique($config->config['plugins']));
    }

    /**
     * Asserts that two lists hold the same plugin names, whatever their order.
     *
     * @param list<string> $expected The names that should be there
     * @param list<string> $actual The names found
     * @param string $message What to say when they differ
     */
    private static function assertSameNames(array $expected, array $actual, string $message = ''): void
    {
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual, $message);
    }

    /**
     * Catches: a 1.x site that ran on the default plugins (no stored list, or an empty one) losing Status, Text, Photo and the rest after the upgrade,
     * because a list holding only the legacy pages plugin replaced the defaults.
     *
     * @dataProvider noList
     */
    public function testASiteWithNoStoredListKeepsTheDefaultPluginsAndGetsTheLegacyPagesPlugin(array $settings): void
    {
        $before = self::running($settings, []);
        self::assertContains('Status', $before);

        self::assertSameNames([...$before, 'LegacyPages'], self::running(LegacyPagesPlugin::added($settings, []), []));
    }

    /**
     * Catches: the same loss for a site that had chosen its home page content and so also gets the home page plugin.
     *
     * @dataProvider noList
     */
    public function testASiteWithNoStoredListKeepsTheDefaultPluginsAndGetsTheHomePagePlugin(array $settings): void
    {
        $settings['default_feed_content'] = ['photos'];
        $before = self::running($settings, []);

        $after = LegacyPagesPlugin::added(HomepageTypesPlugin::added($settings, []), []);

        self::assertSameNames([...$before, 'HomepageTypes', 'LegacyPages'], self::running($after, []));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function noList(): array
    {
        return ['no list' => [['title' => 'My site']], 'an empty list' => [['title' => 'My site', 'plugins' => []]]];
    }

    /**
     * Catches: a site whose config.ini lists as many plugins as its stored list (or more) not getting the legacy pages plugin at all, because the
     * boot list replaces the stored one entry by entry and overwrote the entry the upgrade appended.
     */
    public function testAPluginListInTheBootConfigurationDoesNotOverwriteTheAddedPlugin(): void
    {
        $settings = ['plugins' => ['Status', 'Text']];
        foreach ([['IndiePub', 'ActivityPub'], ['IndiePub', 'ActivityPub', 'Photo', 'Portfolios']] as $pinned) {
            $boot = ['plugins' => $pinned];
            $before = self::running($settings, $boot);

            self::assertSameNames([...$before, 'LegacyPages'], self::running(LegacyPagesPlugin::added($settings, $boot), $boot), implode(', ', $pinned));
        }
    }

    /**
     * Catches: a site with no stored list whose boot configuration chooses the defaults (`initial_plugins`, `default_plugins`) or pins a list
     * losing those plugins after the upgrade.
     */
    public function testTheBootConfigurationsDefaultsAreKeptForASiteWithNoStoredList(): void
    {
        foreach ([['initial_plugins' => ['Text']], ['default_plugins' => ['Checkin']], ['plugins' => ['IndiePub', 'Text', 'Photo', 'Status', 'ActivityPub', 'Portfolios', 'Checkin']]] as $boot) {
            $before = self::running([], $boot);

            self::assertSameNames([...$before, 'LegacyPages'], self::running(LegacyPagesPlugin::added([], $boot), $boot), json_encode($boot));
        }
    }

    /** Catches: a stored list that already runs the plugin being given it twice, or its order changed. */
    public function testAListThatRunsThePluginKeepsItsOrder(): void
    {
        self::assertSame(['LegacyPages', 'Status'], LegacyPagesPlugin::added(['plugins' => ['LegacyPages', 'Status']], [])['plugins']);
        self::assertSame(['Status', 'Text'], LegacyPagesPlugin::added(['plugins' => ['Status', 'Text']], ['plugins' => ['LegacyPages']])['plugins'], 'the boot list runs it');
    }
}
