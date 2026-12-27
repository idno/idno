<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Legacy\LegacyGeocoding;
use PHPUnit\Framework\TestCase;

/**
 * What the place lookup asks the site (`Idno\Legacy\LegacyGeocoding`): the `geocoder_url` setting as it is held, against the configuration it reads.
 * A site that never set it is not the same as a site that set it empty (the first uses the public server, the second switched the lookup off).
 */
final class LegacyGeocodingTest extends TestCase
{
    private mixed $before;

    private mixed $beforeSearch;

    /** Remembers the site's two geocoder settings so a test can change them. */
    protected function setUp(): void
    {
        $this->before = Idno::site()->config()->geocoder_url;
        $this->beforeSearch = Idno::site()->config()->geocoder_search_url;
    }

    /** Puts the two geocoder settings back as they were. */
    protected function tearDown(): void
    {
        Idno::site()->config()->geocoder_url = $this->before;
        Idno::site()->config()->geocoder_search_url = $this->beforeSearch;
    }

    // Catches: a site that never set the setting being told it switched the lookup off (or the reverse)
    public function testASettingThatWasNeverSetIsNullAndAnEmptyOneIsEmpty(): void
    {
        $adapter = new LegacyGeocoding();

        Idno::site()->config()->geocoder_url = null;
        $this->assertNull($adapter->endpoint());
        Idno::site()->config()->geocoder_url = '';
        $this->assertSame('', $adapter->endpoint());
    }

    // Catches: the lookup not following the address an owner configured (their own Nominatim)
    public function testTheConfiguredAddressIsTheOneAsked(): void
    {
        Idno::site()->config()->geocoder_url = 'https://nominatim.example.org/reverse';

        $this->assertSame('https://nominatim.example.org/reverse', (new LegacyGeocoding())->endpoint());
    }

    // Catches: a setting of the wrong shape (a list from config.ini) breaking the page instead of switching the lookup off
    public function testASettingThatIsNotTextIsEmpty(): void
    {
        Idno::site()->config()->geocoder_url = ['https://a.example/', 'https://b.example/'];

        $this->assertSame('', (new LegacyGeocoding())->endpoint());
    }

    // Catches: the search address being taken for the reverse one, or an unset search setting for a switched-off one
    public function testTheSearchSettingIsHeldOnItsOwn(): void
    {
        $adapter = new LegacyGeocoding();

        Idno::site()->config()->geocoder_search_url = null;
        $this->assertNull($adapter->searchEndpoint());
        Idno::site()->config()->geocoder_search_url = 'https://search.example.org/find';
        $this->assertSame('https://search.example.org/find', $adapter->searchEndpoint());
        Idno::site()->config()->geocoder_search_url = '';
        $this->assertSame('', $adapter->searchEndpoint());
    }
}
