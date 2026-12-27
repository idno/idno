<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The check-in form's place lookup over HTTP, on a site of its own whose `geocoder_url` is a page of the site (`/_test/remote/<name>` answers as the
 * server would, `/_test/sink/<name>` records what was sent): who may ask, what the site sends, what it keeps, and what an owner can switch off.
 */
final class PlaceLookupSiteTest extends PrivateSiteTestCase
{
    private const CAFE = '{"display_name":"The Cafe, 2 Cafe Road, Springfield","address":{"shop":"The Cafe","road":"Cafe Road"}}';

    /** Points the site's place lookup (`geocoder_url`) at a path of the site itself. */
    private function useLookupAt(string $path): void
    {
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->geocoder_url = ' . $this->literal($this->baseUrl() . $path) . '; $config->save();');
    }

    /** Asks the check-in form's lookup, as the signed-in member with the cookie, with the given query string, and returns the answer. */
    private function ask(string $cookie, string $query = 'lat=51.5033&long=-0.1195'): SiteResponse
    {
        return $this->site()->request('GET', 'service/geo/geocoder/?' . $query, ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest']);
    }

    /** @return list<string> the names of the stand-in documents the site fetched since this was last asked, oldest first */
    private function fetched(): array
    {
        return $this->site()->request('GET', '_test/remote-fetched')->json();
    }

    // Catches: a stranger making the site ask a third party for places (and learning where members are)
    public function testAVisitorIsRefusedAndNothingIsAsked(): void
    {
        $this->registerUser('ada');
        $this->useLookupAt('_test/remote/nominatim');
        $this->site()->request('PUT', '_test/remote/nominatim?type=application/json', ['Content-Type' => 'application/json'], self::CAFE);
        $this->fetched();

        $answer = $this->site()->request('GET', 'service/geo/geocoder/?lat=51.5033&long=-0.1195', ['X-Requested-With' => 'XMLHttpRequest']);

        $this->assertSame(403, $answer->status);
        $this->assertSame([], $this->fetched());
    }

    // Catches: the form's lookup not filling the place, or asking the server again for a place it was just told (the policy asks for a cache)
    public function testAMemberGetsThePlaceAndAskingAgainAsksNoOne(): void
    {
        $cookie = $this->registerUser('ada');
        $this->useLookupAt('_test/remote/nominatim');
        $this->site()->request('PUT', '_test/remote/nominatim?type=application/json', ['Content-Type' => 'application/json'], self::CAFE);
        $this->fetched();

        $first = $this->ask($cookie);
        $second = $this->ask($cookie, 'lat=51.50331&long=-0.11949');

        $this->assertSame(200, $first->status);
        $this->assertStringContainsString('application/json', (string) $first->header('Content-Type'));
        $this->assertSame(['status' => 'ok', 'name' => 'The Cafe', 'display_name' => 'The Cafe, 2 Cafe Road, Springfield'], $first->json());
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(['nominatim'], $this->fetched(), 'the second lookup, a few metres away, was answered from the cache');
    }

    // Catches: an owner who switched the lookup off (an empty setting) still having their members' positions sent to a server
    public function testAnEmptySettingSwitchesTheLookupOffAndNothingIsAsked(): void
    {
        $cookie = $this->registerUser('ada');
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->geocoder_url = \'\'; $config->save();');
        $this->fetched();

        $answer = $this->ask($cookie);

        $this->assertSame(200, $answer->status);
        $this->assertSame('off', $answer->json()['status']);
        $this->assertSame([], $this->fetched());
    }

    // Catches: the request telling the lookup server the member, the site's session or anything but the position
    public function testTheRequestTheServerGetsHoldsOnlyThePositionAndTheApplicationsName(): void
    {
        $cookie = $this->registerUser('ada');
        $this->useLookupAt('_test/sink/geocoder-sink');

        $this->ask($cookie);
        $requests = $this->site()->request('GET', '_test/sink/geocoder-sink/log')->json();

        $this->assertCount(1, $requests);
        $this->assertSame(['format', 'lat', 'lon', 'zoom'], array_keys($requests[0]['query']));
        $this->assertSame('51.5033', $requests[0]['query']['lat']);
        $this->assertSame('-0.1195', $requests[0]['query']['lon']);
        $this->assertStringStartsWith('Idno', (string) $requests[0]['headers']['user-agent']);
        $this->assertArrayNotHasKey('cookie', $requests[0]['headers']);
        $this->assertArrayNotHasKey('referer', $requests[0]['headers']);
        $this->assertArrayNotHasKey('authorization', $requests[0]['headers']);
    }

    // Catches: a position that is no position reaching the lookup server, or the form being sent a 500 for it
    public function testAPositionThatIsNoPositionIsABadRequestAndNothingIsAsked(): void
    {
        $cookie = $this->registerUser('ada');
        $this->useLookupAt('_test/remote/nominatim');
        $this->fetched();

        $answer = $this->ask($cookie, 'lat=95&long=10');

        $this->assertSame(400, $answer->status);
        $this->assertSame([], $this->fetched());
    }

    /** Points the site's place search (`geocoder_search_url`) at a path of the site itself, and the reverse lookup at an unused address. */
    private function useSearchAt(string $path): void
    {
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->geocoder_url = ' . $this->literal($this->baseUrl() . '_test/remote/unused') . '; $config->geocoder_search_url = ' . $this->literal($this->baseUrl() . $path) . '; $config->save();');
    }

    // Catches: a typed place not being found when the member presses the button, and the same words asking the server again
    public function testAMemberFindsATypedPlaceAndTheSameWordsAreAnsweredFromTheCache(): void
    {
        $cookie = $this->registerUser('ada');
        $this->useSearchAt('_test/remote/nominatim-search');
        $this->site()->request('PUT', '_test/remote/nominatim-search?type=application/json', ['Content-Type' => 'application/json'], '[{"lat":"51.5033","lon":"-0.1195","name":"The Cafe","display_name":"The Cafe, Springfield"}]');
        $this->fetched();

        $first = $this->ask($cookie, 'q=' . rawurlencode('The Cafe'));
        $second = $this->ask($cookie, 'q=' . rawurlencode('  the cafe'));

        $this->assertSame(['status' => 'ok', 'latitude' => 51.5033, 'longitude' => -0.1195, 'name' => 'The Cafe', 'display_name' => 'The Cafe, Springfield'], $first->json());
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(['nominatim-search'], $this->fetched());
    }

    // Catches: a stranger, or a page opened without the script (a HEAD, a plain navigation), making the site ask a third party for a place
    public function testAVisitorAndANavigationMakeNoSearch(): void
    {
        $cookie = $this->registerUser('ada');
        $this->useSearchAt('_test/remote/nominatim-search');
        $this->fetched();

        $visitor = $this->site()->request('GET', 'service/geo/geocoder/?q=cafe', ['X-Requested-With' => 'XMLHttpRequest']);
        $plain = $this->site()->request('GET', 'service/geo/geocoder/?q=cafe', ['Cookie' => $cookie]);
        $head = $this->site()->request('HEAD', 'service/geo/geocoder/?q=cafe', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest']);

        $this->assertSame(403, $visitor->status);
        $this->assertSame('', $plain->body);
        $this->assertSame('', $head->body);
        $this->assertSame([], $this->fetched());
    }
}
