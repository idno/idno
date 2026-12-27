<?php

declare(strict_types=1);

namespace IdnoPlugins\Checkin\Tests;

use Tests\Characterisation\SiteResponse;
use Tests\Support\PrivateSiteTestCase;

/**
 * A check-in's map is drawn from the tile address the site's administrator chose (OpenStreetMap's unless the `map_tile_url` setting says otherwise, none
 * when it is empty), and the map library is loaded only by a page that draws a map: not by every page of the site, and never from a host that is gone.
 */
final class CheckinMapTest extends PrivateSiteTestCase
{
    private string $cookie = '';

    /** A catalogue of the map's credit in `qaa`, a locale nothing ships (`Tests\Fixtures\TestCatalogue`). */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_TRANSLATIONS' => json_encode(['qaa' => ['© %s contributors' => 'QAA-CONTRIBUTORS-OF %s']], JSON_THROW_ON_ERROR)];
    }

    /** Publishes a check-in as the member "ada" with the given form fields overriding the defaults; returns the new post's path on the site. */
    private function checkIn(array $fields = []): string
    {
        $this->cookie = $this->registerUser('ada');
        $form = $this->site()->request('GET', 'checkin/edit/', ['Cookie' => $this->cookie]);
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m));
        $answer = $this->site()->request('POST', 'checkin/edit/', ['Cookie' => $this->cookie], $fields + ['__bTk' => $m[1], 'publish_status' => 'published', 'access' => 'PUBLIC', 'placename' => 'The Cafe', 'user_address' => '2 Cafe Road', 'lat' => '51.752345', 'long' => '-1.257712', 'body' => 'Coffee']);
        $this->assertSame(302, $answer->status, $this->serverLog());

        return ltrim(substr((string) $answer->header('Location'), strlen($this->baseUrl())), '/');
    }

    /** Sets one site configuration value, in the running site, and saves it. */
    private function setting(string $name, string $value): void
    {
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->' . $name . ' = ' . $this->literal($value) . '; $config->save();');
    }

    /** Fetches a page of the site as a visitor who is not signed in. */
    private function visitor(string $path): SiteResponse
    {
        return $this->site()->request('GET', $path);
    }

    // Catches: every page of the site loading the map library (and a script from a host that no longer serves) because a check-in plugin is on
    public function testAPageThatDrawsNoMapLoadsNoMapFile(): void
    {
        $path = $this->checkIn();

        foreach (['account/settings/', 'checkin/edit/'] as $other) {
            $page = $this->site()->request('GET', $other, ['Cookie' => $this->cookie]);
            $this->assertSame(200, $page->status, $other);
            if ($other !== 'checkin/edit/') {
                $this->assertStringNotContainsString('leaflet', strtolower($page->body), $other . ' draws no map');
            }
        }
        $this->assertStringContainsString('data-tiles="https://tile.openstreetmap.org/{z}/{x}/{y}.png"', $this->visitor($path)->body, 'the check-in\'s own page draws a map from the tile address that is configured');
    }

    // Catches: a map asking a tile host nobody chose; the default is OpenStreetMap's, and the page names the files of the map library and the map script
    public function testTheMapIsDrawnFromOpenStreetMapUnlessTheAdministratorChoseAnother(): void
    {
        $path = $this->checkIn();

        $default = $this->visitor($path)->body;
        $this->assertStringContainsString('data-tiles="https://tile.openstreetmap.org/{z}/{x}/{y}.png"', $default);
        $this->assertStringContainsString('leaflet.js', $default);
        $this->assertStringContainsString('checkin-map.js', $default);

        $this->setting('map_tile_url', 'https://tiles.example.org/{z}/{x}/{y}.png?apikey=k&v=1');
        $custom = $this->visitor($path)->body;
        $this->assertStringContainsString('data-tiles="https://tiles.example.org/{z}/{x}/{y}.png?apikey=k&amp;v=1"', $custom);
        $this->assertStringNotContainsString('tile.openstreetmap.org', $custom);
    }

    // Catches: a tile address with its provider's key under `access_token` or `key` (Mapbox, MapTiler) drawing a broken map because the setting's value was
    // redacted like a secret: a tile key is public, every viewer's browser sends it
    public function testATileAddressWithItsKeyInTheQueryReachesTheMapBoxWhole(): void
    {
        $path = $this->checkIn();

        foreach (['https://tiles.example.org/{z}/{x}/{y}.png?access_token=abc' => 'access_token=abc', 'https://tiles.example.org/{z}/{x}/{y}.png?key=xyz&style=1' => 'key=xyz&amp;style=1'] as $setting => $held) {
            $this->setting('map_tile_url', $setting);
            $this->assertStringContainsString('data-tiles="https://tiles.example.org/{z}/{x}/{y}.png?' . $held . '"', $this->visitor($path)->body);
        }
    }

    // Catches: another tile source's map crediting OpenStreetMap (or nobody): the box carries the administrator's attribution, escaped, only for another source
    public function testAnotherTileSourceCarriesTheAdministratorsAttributionAndOpenStreetMapsCarriesNone(): void
    {
        $path = $this->checkIn();
        $this->assertStringNotContainsString('data-attribution', $this->visitor($path)->body, 'OpenStreetMap\'s own tiles are credited by the script');

        $this->setting('map_tile_url', 'https://tiles.example.org/{z}/{x}/{y}.png');
        $this->setting('map_attribution', '© Example <b>Tiles</b>');
        $this->assertStringContainsString('data-attribution="© Example &lt;b&gt;Tiles&lt;/b&gt;"', $this->visitor($path)->body);
    }

    // Catches: the map's credit staying English ("contributors") on a site in another language, or its words being fixed in front of the name so a translator cannot move OpenStreetMap
    public function testTheMapCreditIsTheReadersLanguageWithAPlaceForTheName(): void
    {
        $path = $this->checkIn();

        $this->assertMatchesRegularExpression('/data-credit="[^"]*%s[^"]*"/', $this->visitor($path)->body, 'the credit carries a place for the name');
        $translated = $this->site()->request('GET', $path, ['Accept-Language' => 'qaa'])->body;
        $this->assertStringContainsString('data-credit="QAA-CONTRIBUTORS-OF %s"', $translated);
    }

    // Catches: an owner who switched maps off (an empty setting), or set something that is not a web address, still having a position sent to a tile host
    public function testAnEmptyOrNonWebTileSettingDrawsNoMapAndShowsThePlaceAsText(): void
    {
        $path = $this->checkIn();

        foreach (['', 'javascript:alert(1)', 'ftp://tiles.example.org/{z}/{x}/{y}.png', '//tiles.example.org/{z}/{x}/{y}.png'] as $setting) {
            $this->setting('map_tile_url', $setting);
            $page = $this->visitor($path)->body;
            $this->assertStringNotContainsString('data-checkin-map', $page, 'no map for ' . $setting);
            $this->assertStringNotContainsString('leaflet', strtolower($page), 'no map library for ' . $setting);
            $this->assertStringContainsString('2 Cafe Road', $page, 'the address is shown as text');
            $this->assertStringContainsString('51.752345, -1.257712', $page, 'and the position');
            $form = $this->site()->request('GET', 'checkin/edit/', ['Cookie' => $this->cookie])->body;
            $this->assertStringNotContainsString('data-checkin-map', $form);
        }
    }

    // Catches: a protected check-in's exact position reaching a visitor through the map (the box's numbers are what the script centres the map and marker on,
    // and the tiles it asks for are for that area)
    public function testAVisitorsMapOfAProtectedCheckinHoldsOnlyTheRoundedPosition(): void
    {
        $path = $this->checkIn(['anonymity' => 'Yes']);

        $visitor = $this->visitor($path)->body;
        $this->assertSame(1, preg_match('/data-latitude="([^"]*)" data-longitude="([^"]*)"/', $visitor, $m));
        $this->assertSame(['51.75', '-1.26'], [rtrim((string) round((float) $m[1], 2), '0'), (string) round((float) $m[2], 2)], 'to two places: about a kilometre');
        $this->assertStringNotContainsString('51.752345', $visitor);
        $this->assertStringNotContainsString('-1.257712', $visitor);
        $this->assertStringNotContainsString('2 Cafe Road', $visitor);

        $owner = $this->site()->request('GET', $path, ['Cookie' => $this->cookie])->body;
        $this->assertStringContainsString('data-latitude="51.752345"', $owner, 'the owner is told the exact position');
    }
}
