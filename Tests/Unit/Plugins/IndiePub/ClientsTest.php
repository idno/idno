<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\IndiePub;

use IdnoPlugins\IndiePub\Service\Clients;
use PHPUnit\Framework\TestCase;

/**
 * The checks the IndieAuth approval makes on the client and the return address before a code or token is sent: both must be plain web addresses of the same
 * origin, with nothing that a browser and PHP would read as different hosts.
 */
final class ClientsTest extends TestCase
{
    /**
     * Catches: a sign-in code or access token sent to a site the member did not approve, because the return address is on another host than the client.
     */
    public function testARedirectAddressOnAnotherHostThanTheClientIsRefused(): void
    {
        $this->assertNotNull((new Clients())->refusal('https://client.example/', 'https://evil.example/callback'));
        $this->assertNotNull((new Clients())->refusal('https://client.example/', 'https://client.example.evil.example/callback'));
        $this->assertNull((new Clients())->refusal('https://client.example/', 'https://CLIENT.example/callback?x=1'));
    }

    /**
     * Catches: a client that is no web address (a script, a file, text, a scheme-less address) being accepted and the code sent to it.
     */
    public function testAClientIdThatIsNotAWebAddressIsRefused(): void
    {
        foreach (['javascript:alert(1)', 'ftp://client.example/', 'file:///etc/passwd', '//client.example/', 'client.example', 'not an address'] as $clientId) {
            $this->assertNotNull((new Clients())->refusal($clientId, 'https://client.example/cb'), $clientId);
        }
        $this->assertNotNull((new Clients())->refusal('https://client.example/', 'javascript:alert(1)'));
    }

    /**
     * Catches: a request with no client or no return address being approved, which would send the code wherever the request says or nowhere checked.
     */
    public function testAMissingClientIsRefused(): void
    {
        $clients = new Clients();
        $this->assertNotNull($clients->refusal(null, 'https://client.example/cb'));
        $this->assertNotNull($clients->refusal('', 'https://client.example/cb'));
        $this->assertNotNull($clients->refusal('https://client.example/', null));
        $this->assertNotNull($clients->refusal('https://client.example/', ''));
        $this->assertNotNull($clients->refusal(null, null));
    }

    /**
     * @return iterable<string, array{string, string}> Each case: a client address and a return address, where one of them names a different host to a browser than to PHP, or another origin.
     */
    public static function shapesThatNameAnotherHostToDifferentPrograms(): iterable
    {
        yield 'a user part in the client' => ['https://user@client.example/', 'https://client.example/cb'];
        yield 'a user and password in the return address' => ['https://client.example/', 'https://user:pass@client.example/cb'];
        yield 'an at sign before the path' => ['https://client.example/', 'https://client.example@evil.example/cb'];
        yield 'a backslash' => ['https://client.example/', 'https://evil.example\\@client.example/cb'];
        yield 'a backslash in the path' => ['https://client.example/', 'https://client.example/a\\b'];
        yield 'a space' => ['https://client.example/', 'https://client.example/a b'];
        yield 'a control character' => ['https://client.example/', "https://client.example/a\tb"];
        yield 'a fragment in the return address' => ['https://client.example/', 'https://client.example/cb#evil'];
        yield 'a fragment in the client' => ['https://client.example/#x', 'https://client.example/cb'];
        yield 'another scheme' => ['https://client.example/', 'http://client.example/cb'];
        yield 'another port' => ['https://client.example/', 'https://client.example:8443/cb'];
        yield 'the other scheme with the default port written out' => ['http://client.example/', 'https://client.example:80/cb'];
    }

    /**
     * Catches: a code sent to a host a browser and PHP read differently, to another scheme, or to another service on the client's host.
     */
    public function testAddressesProgramsReadDifferentlyAreRefused(): void
    {
        foreach (self::shapesThatNameAnotherHostToDifferentPrograms() as $shape => [$clientId, $redirectUri]) {
            $this->assertNotNull((new Clients())->refusal($clientId, $redirectUri), $shape);
        }
    }

    /**
     * Catches: a client that leaves its port out being refused when it redirects with the scheme's own port written, or the reverse.
     */
    public function testAMissingPortIsTheSchemesOwn(): void
    {
        $clients = new Clients();
        $this->assertNull($clients->refusal('https://client.example/', 'https://client.example:443/cb'));
        $this->assertNull($clients->refusal('http://client.example:80/', 'http://client.example/cb'));
        $this->assertNull($clients->refusal('http://localhost:3000/', 'http://localhost:3000/cb'));
    }

    /**
     * Catches: a member being refused a sign-in as themselves, or approving one as somebody else.
     */
    public function testOnlyTheMembersOwnAddressTheSitesAddressOrNothingIsTheMembers(): void
    {
        $clients = new Clients();
        $member = 'https://site.example/profile/ada';
        $site = 'https://site.example/';
        $this->assertTrue($clients->isAddressOfMember(null, $member, $site));
        $this->assertTrue($clients->isAddressOfMember('', $member, $site));
        $this->assertTrue($clients->isAddressOfMember('https://site.example/profile/ada/', $member, $site));
        $this->assertTrue($clients->isAddressOfMember('https://SITE.example', $member, $site));
        $this->assertFalse($clients->isAddressOfMember('https://site.example/profile/bob', $member, $site));
        $this->assertFalse($clients->isAddressOfMember('https://other.example/profile/ada', $member, $site));
        $this->assertFalse($clients->isAddressOfMember('javascript:alert(1)', $member, $site));
    }

    /**
     * Catches: a client being refused for writing its scheme or host in capitals (both are case-insensitive), or an address with an `@` only in its
     * query being refused as if it had a user part.
     */
    public function testCapitalsAndAnAtSignInTheQueryAreFine(): void
    {
        $clients = new Clients();
        $this->assertNull($clients->refusal('HTTPS://Client.Example/', 'https://client.example/cb'));
        $this->assertNull($clients->refusal('https://client.example/', 'https://client.example/cb?email=a@b.example'));
    }

    /**
     * Catches: an address PHP cannot read (a port out of range) or with empty userinfo being taken for a plain client address.
     */
    public function testAPortOutOfRangeAndEmptyUserinfoAreRefused(): void
    {
        $clients = new Clients();
        $this->assertNotNull($clients->refusal('https://client.example:99999/', 'https://client.example:99999/cb'));
        $this->assertNotNull($clients->refusal('https://@client.example/', 'https://client.example/cb'));
        $this->assertNotNull($clients->refusal('https://client.example/', 'https://@client.example/cb'));
    }
}
