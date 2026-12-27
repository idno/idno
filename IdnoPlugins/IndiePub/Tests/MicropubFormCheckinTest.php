<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Tests;

use Tests\Support\PrivateSiteTestCase;

/**
 * A check-in sent to the Micropub endpoint as an ordinary form (what OwnYourSwarm-style clients send) is published at the position it names, and a position
 * that is none is refused with `invalid_request`: the form-encoded path used to end in a fatal error, so the client was told the server broke.
 */
final class MicropubFormCheckinTest extends PrivateSiteTestCase
{
    private const TOKEN = 'form-checkin-test-token-0123456789abcdef';

    /** Registers the member "ada" and gives her a token that may create posts. */
    private function member(): void
    {
        $this->registerUser('ada');
        $this->runInSite('$u = \Idno\Entities\User::getByHandle("ada"); $u->indieauth_tokens = [' . json_encode(self::TOKEN) . ' => ["me" => "http://example.com/", "redirect_uri" => "http://client.example.com/callback", "scope" => "create", "client_id" => "http://client.example.com/", "issued_at" => time(), "nonce" => 1]]; $u->save(true); return true;');
    }

    /**
     * Posts the form fields to the Micropub endpoint with the member's token.
     *
     * @param array<string, string> $fields form fields of the request
     */
    private function send(array $fields): \Tests\Characterisation\SiteResponse
    {
        return $this->site()->request('POST', 'micropub/endpoint', ['Authorization' => 'Bearer ' . self::TOKEN], $fields);
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed} */
    private function stored(): array
    {
        return $this->runInSite('$c = \IdnoPlugins\Checkin\Checkin::get([], [], 5); if (!$c) { return [null, null, null]; } $c = $c[0]; return [$c->lat, $c->long, $c->placename];');
    }

    public function testAFormCheckinWithAGeoUriIsPublishedAtThatPosition(): void
    {
        $this->member();

        $answer = $this->send(['h' => 'checkin', 'place_name' => 'The Cafe', 'location' => 'geo:51.5033,-0.1195;u=35']);

        $this->assertSame(201, $answer->status, $this->serverLog());
        $this->assertSame(['51.5033', '-0.1195', 'The Cafe'], array_map('strval', $this->stored()));
    }

    public function testAFormCheckinWithLatitudeAndLongitudeIsPublishedAtThatPosition(): void
    {
        $this->member();

        $answer = $this->send(['h' => 'checkin', 'place_name' => 'The Cafe', 'latitude' => '48.8584', 'longitude' => '2.2945']);

        $this->assertSame(201, $answer->status, $this->serverLog());
        $this->assertSame(['48.8584', '2.2945', 'The Cafe'], array_map('strval', $this->stored()));
    }

    public function testAFormCheckinWhosePositionIsNoneIsRefusedAndStoresNothing(): void
    {
        $this->member();

        $answer = $this->send(['h' => 'checkin', 'place_name' => 'Nowhere', 'location' => 'geo:north,west']);

        $this->assertSame(400, $answer->status, $this->serverLog());
        $this->assertSame('invalid_request', $answer->json()['error'] ?? null);
        $this->assertSame([null, null, null], $this->stored(), 'no check-in was made');
    }

    // A client may name the place by the address of its h-card in `location`: the check-in is published at its latitude and longitude, not refused
    public function testAFormCheckinWhoseLocationIsAPlaceAddressUsesItsLatitudeAndLongitude(): void
    {
        $this->member();

        $answer = $this->send(['h' => 'checkin', 'place_name' => 'The Cafe', 'location' => 'https://foursquare.com/v/the-cafe,4b5', 'latitude' => '48.8584', 'longitude' => '2.2945']);

        $this->assertSame(201, $answer->status, $this->serverLog());
        $this->assertSame(['48.8584', '2.2945', 'The Cafe'], array_map('strval', $this->stored()));
    }

    // The same place address with no position is a check-in at a named place and nowhere in particular
    public function testAFormCheckinWhoseLocationIsAPlaceAddressAndHasNoPositionIsPublished(): void
    {
        $this->member();

        $answer = $this->send(['h' => 'checkin', 'place_name' => 'The Cafe', 'location' => 'https://foursquare.com/v/the-cafe']);

        $this->assertSame(201, $answer->status, $this->serverLog());
        $this->assertSame('The Cafe', (string) $this->stored()[2]);
    }
}
