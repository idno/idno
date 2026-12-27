<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The address IndieAuth tells an app is the member's own, as the site has it when it answers: a site that moves does not go on telling apps the address it had
 * (an app that is told another identity than the one it signed in refuses the sign-in), and a code or a token made before the address was left out of what is
 * stored still works.
 */
final class IndieAuthMovedSiteTest extends PrivateSiteTestCase
{
    private const CLIENT = 'https://client.example/';

    private const REDIRECT = 'https://client.example/cb';

    /**
     * Issues an IndieAuth authorization code to a member for the test client, inside the site.
     *
     * @param string $handle The handle of the member the code is issued to.
     * @param string $scope The scope the code is approved for; empty for a plain sign-in.
     * @return string The code.
     */
    private function issueCode(string $handle, string $scope): string
    {
        return (string) $this->runInSite(sprintf(
            '$member = \\Idno\\Entities\\User::getByHandle(%s); return \\Idno\\Core\\Idno::container()->get(\\IdnoPlugins\\IndiePub\\Service\\Codes::class)->issue($member, %s, %s, %s, "state", null, null);',
            $this->literal($handle),
            $this->literal(self::CLIENT),
            $this->literal(self::REDIRECT),
            $this->literal($scope),
        ));
    }

    /** Catches: a moved site telling apps the old address as the member's identity, so that the app refuses the sign-in. */
    public function testASignInAndATokenAnswerWithTheMembersAddressAtTheNewAddress(): void
    {
        $this->addUser('ada');
        $moved = $this->startExtraServer([]);
        $client = new HttpSiteClient($moved);
        $this->assertNotSame($this->baseUrl(), $moved);

        $signIn = $client->request('POST', 'indieauth/auth', [], ['code' => $this->issueCode('ada', ''), 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT]);
        $this->assertSame(200, $signIn->status, $signIn->body);
        $this->assertSame($moved, $signIn->json()['me'], 'the sign-in');

        $issued = $client->request('POST', 'indieauth/token', [], ['code' => $this->issueCode('ada', 'create'), 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT]);
        $this->assertSame(200, $issued->status, $issued->body);
        $this->assertSame($moved, $issued->json()['me'], 'the token response');

        $described = $client->request('GET', 'indieauth/token', ['Authorization' => 'Bearer ' . $issued->json()['access_token']]);
        $this->assertSame(200, $described->status);
        parse_str($described->body, $data);
        $this->assertSame($moved, $data['me'], 'the description of the token');
        $this->assertSame('me', array_key_first($data), 'the address comes first, as it always did');

        $stored = $this->runInSite('$m = \Idno\Entities\User::getByHandle("ada"); return array_values((array) $m->indieauth_tokens);');
        $this->assertCount(1, $stored);
        $this->assertArrayNotHasKey('me', $stored[0], 'no address of the site is kept with a token');
    }

    /** Catches: a site's apps signed out by an upgrade, because the codes and tokens they hold were made when an address was stored with them. */
    public function testACodeAndATokenStoredBeforeTheAddressWasLeftOutStillWork(): void
    {
        $this->addUser('ada');
        $this->runInSite(<<<'PHP'
        $member = \Idno\Entities\User::getByHandle('ada');
        $member->indieauth_codes = [$member->getID() . '.' . str_repeat('a', 64) => ['me' => 'https://old.example/profile/ada', 'redirect_uri' => 'https://client.example/cb', 'scope' => 'create', 'state' => 's', 'client_id' => 'https://client.example/', 'code_challenge' => null, 'code_challenge_method' => null, 'issued_at' => time()]];
        $member->indieauth_tokens = [str_repeat('b', 64) => ['me' => 'https://old.example/profile/ada', 'redirect_uri' => 'https://client.example/cb', 'scope' => 'create', 'client_id' => 'https://client.example/', 'issued_at' => time()]];
        $member->save(true);
        return true;
        PHP);
        $moved = $this->startExtraServer([]);
        $client = new HttpSiteClient($moved);
        $id = $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');

        $token = $client->request('GET', 'indieauth/token', ['Authorization' => 'Bearer ' . str_repeat('b', 64)]);
        $this->assertSame(200, $token->status, 'a token made before still describes itself');
        parse_str($token->body, $data);
        $this->assertSame($moved, $data['me'], 'with the address the site has now, not the one stored with it');
        $this->assertSame('me', array_key_first($data));

        $redeemed = $client->request('POST', 'indieauth/auth', [], ['code' => $id . '.' . str_repeat('a', 64), 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT]);
        $this->assertSame(200, $redeemed->status, 'a code made before can still be redeemed');
        $this->assertSame($moved, $redeemed->json()['me']);
    }
}
