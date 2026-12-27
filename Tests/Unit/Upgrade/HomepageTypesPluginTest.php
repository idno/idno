<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Core\Config;
use Idno\Upgrade\HomepageTypesPlugin;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade of the 1.x choice of home page content into the plugin that reads it, leaving the rest of the settings as they were.
 */
final class HomepageTypesPluginTest extends TestCase
{
    /**
     * A site that had chosen its home page content gets the plugin that reads the choice, appended to its list of plugins and listed once, with the
     * rest of its settings as they were. Catches: an upgraded site whose home page suddenly lists every type, or lists the plugin twice.
     */
    public function testASiteThatHadChosenGetsThePluginOnceAndNothingElseChanges(): void
    {
        $settings = ['title' => 'My site', 'plugins' => ['Status', 'Text'], 'default_feed_content' => ['photos']];

        $added = HomepageTypesPlugin::added($settings);

        $this->assertSame(['Status', 'Text', 'HomepageTypes'], $added['plugins']);
        $this->assertSame($added, HomepageTypesPlugin::added($added), 'working it out again from its own answer adds nothing');
        unset($added['plugins']);
        unset($settings['plugins']);
        $this->assertSame($settings, $added);
    }

    /**
     * Catches: a site that never chose being given a plugin it has no use for.
     *
     * @dataProvider noChoice
     */
    public function testASiteWithNoChoiceComesBackAsItWas(mixed $choice): void
    {
        $settings = ['plugins' => ['Status'], 'default_feed_content' => $choice];

        $this->assertSame($settings, HomepageTypesPlugin::added($settings));
        $this->assertSame(['plugins' => ['Status']], HomepageTypesPlugin::added(['plugins' => ['Status']]));
    }

    /** @return array<string, array{0: mixed}> */
    public static function noChoice(): array
    {
        return ['false' => [false], 'an empty list' => [[]], 'text' => ['photos'], 'null' => [null]];
    }

    /**
     * Catches: an upgraded site losing a plugin from its list because the stored list had odd keys, or being given a list made of junk.
     */
    public function testEveryStoredNameIsKeptWhateverTheShapeOfTheList(): void
    {
        $choice = ['default_feed_content' => ['photos']];

        $this->assertSame(['Status', 'Text', 'HomepageTypes'], HomepageTypesPlugin::added(['plugins' => [3 => 'Status', 7 => 'Text']] + $choice)['plugins']);
        $this->assertSame(['Status', 'Text', 'HomepageTypes'], HomepageTypesPlugin::added(['plugins' => ['a' => 'Status', 'b' => 'Text']] + $choice)['plugins']);
        $this->assertSame(['Status', 'HomepageTypes'], HomepageTypesPlugin::added(['plugins' => ['Status', ['nested'], 5]] + $choice)['plugins']);
        $this->assertSame([...Config::INITIAL_PLUGINS, 'HomepageTypes'], HomepageTypesPlugin::added(['plugins' => 'Status'] + $choice)['plugins'], 'no list: the defaults');
        $this->assertSame([...Config::INITIAL_PLUGINS, 'HomepageTypes'], HomepageTypesPlugin::added(['plugins' => true] + $choice)['plugins'], 'no list: the defaults');
    }

    /**
     * Catches: a settings document with no list of plugins having the list made from the one plugin (which drops the default plugins the site ran
     * on), or a list a plugin already holds changed.
     */
    public function testAListThatIsMissingIsMadeFromTheDefaultsAndOneThatHasThePluginIsKept(): void
    {
        $this->assertSame([...Config::INITIAL_PLUGINS, 'HomepageTypes'], HomepageTypesPlugin::added(['default_feed_content' => ['photos']])['plugins']);
        $kept = ['plugins' => ['HomepageTypes', 'Status'], 'default_feed_content' => ['photos']];
        $this->assertSame($kept, HomepageTypesPlugin::added($kept));
    }
}
