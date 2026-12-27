<?php

declare(strict_types=1);

namespace IdnoPlugins\Checkin\Tests;

use Tests\Support\PrivateSiteTestCase;

/**
 * A check-in's position is a position: a latitude and a longitude that are numbers in range, or none at all (a check-in can be made of a place and an
 * address alone). The form is the member's only way to type one, so what is not a position is refused with what was typed, and nothing is stored.
 */
final class CheckinPositionTest extends PrivateSiteTestCase
{
    /** @return array<string, array{string, string}> */
    public static function positionsThatAreNotPositions(): array
    {
        return [
            'degrees, minutes and a letter' => ["51°30'N", '-0.1195'],
            'a latitude out of range' => ['91', '0'],
            'a longitude out of range' => ['0', '181'],
            'words' => ['here', 'there'],
            'an exponent' => ['1e2', '3'],
            'only a latitude' => ['51.5033', ''],
            'only a longitude' => ['', '-0.1195'],
        ];
    }

    /** Posts the check-in form as the member with the cookie, with a fresh form token and the given fields added, and returns the answer. */
    private function post(string $cookie, array $fields): \Tests\Characterisation\SiteResponse
    {
        $form = $this->site()->request('GET', 'checkin/edit/', ['Cookie' => $cookie]);
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m));

        return $this->site()->request('POST', 'checkin/edit/', ['Cookie' => $cookie], ['__bTk' => $m[1], 'publish_status' => 'published'] + $fields);
    }

    /** The path (relative to the site) of the page the answer redirects to. */
    private function pathOf(\Tests\Characterisation\SiteResponse $answer): string
    {
        return ltrim(substr((string) $answer->header('Location'), strlen($this->baseUrl())), '/');
    }

    /** How many check-ins the site holds. */
    private function stored(): int
    {
        return (int) $this->runInSite('return count(\IdnoPlugins\Checkin\Checkin::get([], [], 20) ?: []);');
    }

    // Catches: `51°30'N` (or one of the two numbers) being saved as the position, so the check-in has no map and no geo data though the member gave one
    /**
     * A latitude and longitude that are not both numbers in range are refused with the form drawn again, and no check-in is stored.
     *
     * @dataProvider positionsThatAreNotPositions
     * @param string $latitude  The latitude as typed into the form.
     * @param string $longitude The longitude as typed into the form.
     */
    public function testAPositionThatIsNotOneIsRefusedWithWhatWasTypedAndNothingIsStored(string $latitude, string $longitude): void
    {
        $cookie = $this->registerUser('ada');

        $answer = $this->post($cookie, ['placename' => 'The Cafe', 'lat' => $latitude, 'long' => $longitude, 'body' => 'Coffee']);

        $this->assertSame(400, $answer->status, $this->serverLog());
        $this->assertStringContainsString('value="The Cafe"', $answer->body);
        $this->assertStringContainsString('name="lat"', $answer->body);
        $this->assertSame(0, $this->stored());
    }

    // Catches: a member with no way to find a position (no location in the browser) being unable to check in at all
    public function testACheckinOfAPlaceAloneIsSavedAndDrawnWithoutAPosition(): void
    {
        $cookie = $this->registerUser('ada');

        $answer = $this->post($cookie, ['placename' => 'The Cafe', 'user_address' => '2 Cafe Road', 'lat' => '', 'long' => '', 'body' => 'Coffee']);

        $this->assertSame(302, $answer->status, $this->serverLog());
        $address = $this->pathOf($answer);
        $page = $this->site()->request('GET', $address, ['Cookie' => $cookie]);
        $this->assertSame(200, $page->status, $this->serverLog());
        $this->assertStringContainsString('The Cafe', $page->body, 'the place is named');
        $this->assertStringNotContainsString('p-latitude', $page->body);
        $json = $this->site()->request('GET', $address . '?_t=json', ['Cookie' => $cookie]);
        $this->assertSame(200, $json->status);
        $this->assertSame('The Cafe', $this->runInSite('$c = \IdnoPlugins\Checkin\Checkin::get([], [], 1)[0]; return $c->location()["placename"];'));
        $jsonLd = $this->runInSite('$c = \IdnoPlugins\Checkin\Checkin::get([], [], 1)[0]; return $c->jsonLDSerialise()["location"];');
        $this->assertArrayNotHasKey('geo', $jsonLd);
        $federated = $this->runInSite('$c = \IdnoPlugins\Checkin\Checkin::get([], [], 1)[0]; return \IdnoPlugins\ActivityPub\ActivityBuilder::buildObject($c);');
        $this->assertArrayNotHasKey('location', $federated, 'other servers are given no position that does not exist');
    }

    // Catches: a Micropub client's float (it reaches the form's code as text such as "1.0E-5", or with a dozen decimals) being refused as no position
    public function testAPositionWrittenAsAFloatIsStoredAsThePlainNumberItIs(): void
    {
        $this->assertSame('0.00001', \IdnoPlugins\Checkin\Checkin::plainCoordinate('1.0E-5', 90));
        $this->assertSame('51.5033', \IdnoPlugins\Checkin\Checkin::plainCoordinate(' 51.5033 ', 90));
        $this->assertSame('0', \IdnoPlugins\Checkin\Checkin::plainCoordinate('-0.0', 90));
        $this->assertNotNull(\IdnoPlugins\Checkin\Checkin::plainCoordinate('51.123456789012345678', 90));
        foreach (['91', '1e3', '0x1F', "51°30'N", 'NAN', 'INF', ''] as $bad) {
            $this->assertNull(\IdnoPlugins\Checkin\Checkin::plainCoordinate($bad, 90), $bad);
        }
        $this->assertSame('-179.5', \IdnoPlugins\Checkin\Checkin::plainCoordinate('-179.5', 180));
    }

    // Catches: a stored latitude of 120 (an old or imported record) being drawn as a position: a latitude is at most 90
    public function testAStoredLatitudeOutOfRangeIsNoPosition(): void
    {
        $location = $this->runInSite('$c = new \IdnoPlugins\Checkin\Checkin(); $c->lat = "120"; $c->long = "10"; return $c->locationFor(null);');
        $this->assertNull($location['latitude']);
        $this->assertEquals(10.0, $location['longitude']);
    }

    // Catches: the equator or the prime meridian (a latitude or longitude of 0) being taken for "no position"
    public function testAPositionWithAZeroIsAPosition(): void
    {
        $cookie = $this->registerUser('ada');

        $answer = $this->post($cookie, ['placename' => 'Null Island', 'lat' => '0', 'long' => '0', 'body' => 'Here']);

        $this->assertSame(302, $answer->status, $this->serverLog());
        $page = $this->site()->request('GET', $this->pathOf($answer), ['Cookie' => $cookie]);
        $this->assertStringContainsString('p-latitude', $page->body);
    }
}
