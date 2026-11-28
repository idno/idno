<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Idno\Core\HomepageTypesSwitchOn;
use PHPUnit\Framework\TestCase;

/**
 * Who gets the HomepageTypes plugin switched on, once: a site that had chosen which content types its home page lists.
 */
final class HomepageTypesSwitchOnTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /**
     * A site that had chosen gets the plugin added to its list of plugins, the rest of its settings untouched, and the marker. Catches: an upgraded
     * site whose home page suddenly lists every content type because the setting that narrowed it has no plugin to read it.
     */
    public function testASiteThatHadChosenGetsThePluginAndTheMarker(): void
    {
        $stored = ['title' => 'My site', 'plugins' => ['Status', 'Text'], 'default_feed_content' => ['statusupdates', 'photos']];

        $document = HomepageTypesSwitchOn::apply($stored, [], true, self::NOW, ['Status', 'Text']);

        $this->assertSame(['Status', 'Text', 'HomepageTypes'], $document['plugins']);
        $this->assertSame(self::NOW, $document['homepage_types_migrated']);
        unset($document['plugins'], $document['homepage_types_migrated'], $stored['plugins']);
        $this->assertSame($stored, $document, 'nothing else changes');
    }

    /**
     * Catches: the switch-on running again, whatever else is stored, and so enabling a plugin an administrator switched off.
     */
    public function testASiteWithTheMarkerIsNeverTouched(): void
    {
        $stored = ['plugins' => ['Status'], 'default_feed_content' => ['photos'], 'homepage_types_migrated' => 1_700_000_000];

        $this->assertNull(HomepageTypesSwitchOn::apply($stored, [], true, self::NOW, ['Status']));
    }

    /**
     * Catches: a site that never chose being given a plugin it has no use for.
     *
     * @dataProvider noChoice
     */
    public function testASiteWithNoChoiceGetsTheMarkerAndNoPlugin(mixed $choice): void
    {
        $stored = ['plugins' => ['Status'], 'default_feed_content' => $choice];

        $document = HomepageTypesSwitchOn::apply($stored, [], true, self::NOW, ['Status']);

        $this->assertSame(['Status'], $document['plugins']);
        $this->assertSame(self::NOW, $document['homepage_types_migrated']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function noChoice(): array
    {
        return ['false' => [false], 'an empty list' => [[]], 'a list of nothing' => [['', null, 7]], 'text' => ['photos']];
    }

    /**
     * Catches: a site whose server configuration turns the plugin off (or that has no such plugin directory) having it added to its stored list anyway.
     */
    public function testAPluginTheServerBarsOrThatIsNotThereIsNotEnabled(): void
    {
        $stored = ['plugins' => ['Status'], 'default_feed_content' => ['photos']];

        $barred = HomepageTypesSwitchOn::apply($stored, ['antiplugins' => ['HomepageTypes']], true, self::NOW, ['Status']);
        $absent = HomepageTypesSwitchOn::apply($stored, [], false, self::NOW, ['Status']);
        $barredButAlwaysOn = HomepageTypesSwitchOn::apply($stored, ['antiplugins' => ['HomepageTypes'], 'alwaysplugins' => ['HomepageTypes']], true, self::NOW, ['Status']);

        $this->assertSame(['Status'], $barred['plugins']);
        $this->assertSame(self::NOW, $barred['homepage_types_migrated'], 'the marker is written all the same');
        $this->assertSame(['Status'], $absent['plugins']);
        $this->assertSame(['Status', 'HomepageTypes'], $barredButAlwaysOn['plugins'], 'a plugin the server also keeps on is not barred');
    }

    /**
     * Catches: a stored settings document with no list of plugins (the site runs on the plugins it was given by default) losing those plugins when
     * the list is created with only the new one.
     */
    public function testWithNoStoredListTheListThatIsInUseIsKept(): void
    {
        $document = HomepageTypesSwitchOn::apply(['default_feed_content' => ['photos']], [], true, self::NOW, ['Status', 'Text']);

        $this->assertSame(['Status', 'Text', 'HomepageTypes'], $document['plugins']);
    }
}
