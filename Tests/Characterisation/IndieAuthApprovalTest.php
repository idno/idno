<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The IndieAuth approval page: what a signed-in member may approve, and where the code may be sent. Each test has a site of its own with two
 * members, ada (signed in) and bob.
 */
final class IndieAuthApprovalTest extends PrivateSiteTestCase
{
    private string $cookie = '';

    protected function setUp(): void
    {
        parent::setUp();
        // On a site of one member every address is the member's; these tests need members with addresses of their own
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->single_user = false; $config->save(); return true;');
        $this->cookie = $this->registerUser('ada');
        $this->addUser('bob');
    }

    /**
     * @return array<string, string> the fields a client sends the member's browser to the approval page with
     */
    private function request(string $me): array
    {
        return [
            'me' => $me,
            'client_id' => 'http://client.example.com/',
            'redirect_uri' => 'http://client.example.com/callback',
            'state' => 'state-' . bin2hex(random_bytes(4)),
            'scope' => 'create',
        ];
    }

    /**
     * Approves $fields (which may be changed from what the form showed) as ada.
     */
    private function approve(array $fields, array $changes = []): SiteResponse
    {
        $form = $this->site()->request('GET', 'indieauth/auth?' . http_build_query($fields), ['Cookie' => $this->cookie]);
        $this->assertSame(200, $form->status, 'the member is shown the approval form');

        return $this->site()->request('POST', 'indieauth/approve', ['Cookie' => $this->cookie], $changes + $fields + self::formToken($form->body, 'indieauth/approve'));
    }

    private function profileOf(string $handle): string
    {
        $address = $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getIndieAuthURL();');
        $this->assertIsString($address);

        return $address;
    }

    private function codesOf(string $handle): int
    {
        return (int) $this->runInSite('return count((array) \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->indieauth_codes);');
    }

    public function testAMemberCannotApproveASignInAsAnotherMember(): void
    {
        $fields = $this->request($this->profileOf('ada'));

        $answer = $this->approve($fields, ['me' => $this->profileOf('bob')]);

        $this->assertSame(403, $answer->status);
        $this->assertStringNotContainsString('code=', (string) $answer->header('Location'), 'no code is sent to the client');
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored for the member who approved');
        $this->assertSame(0, $this->codesOf('bob'), 'and none for the member named');
    }

    public function testTheCodeIsIssuedForTheMembersOwnAddressWhenNoAddressIsPosted(): void
    {
        $own = $this->profileOf('ada');

        $answer = $this->approve($this->request($own), ['me' => '']);

        $this->assertSame(302, $answer->status);
        $this->assertSame(1, preg_match('#^http://client\.example\.com/callback\?code=([0-9a-f.-]+)&state=[^&]*&me=(\S+)$#', (string) $answer->header('Location'), $m), (string) $answer->header('Location'));
        $this->assertSame($own, urldecode($m[2]), 'the client is told the member who approved');
        $redeemed = $this->site()->request('POST', 'indieauth/auth', [], ['code' => $m[1], 'client_id' => 'http://client.example.com/', 'redirect_uri' => 'http://client.example.com/callback']);
        $this->assertSame($own, $redeemed->json()['me'] ?? null);
    }

    public function testApprovalWithoutAClientIsRefused(): void
    {
        // A code sent to any host when the client is left out
        foreach ([['client_id' => ''], ['redirect_uri' => '']] as $change) {
            $answer = $this->approve($this->request($this->profileOf('ada')), $change);

            $this->assertSame(400, $answer->status, json_encode($change) ?: '');
            $this->assertStringNotContainsString('code=', (string) $answer->header('Location'));
        }
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
    }

    public function testApprovalWithAddressesThatAreNotOnOneWebSiteIsRefused(): void
    {
        // A code sent to a script address, or to a host other than the client's
        foreach ([
            ['redirect_uri' => 'javascript://client.example.com/%0Aalert(1)'],
            ['client_id' => 'client.example.com', 'redirect_uri' => 'client.example.com/callback'],
            ['redirect_uri' => 'http://other.example.com/callback'],
        ] as $change) {
            $answer = $this->approve($this->request($this->profileOf('ada')), $change);

            $this->assertSame(400, $answer->status, json_encode($change) ?: '');
            $this->assertStringNotContainsString('code=', (string) $answer->header('Location'));
        }
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
    }

    public function testApprovalRefusesAReturnAddressThatIsNotTheClientsOwnPlainAddress(): void
    {
        // A code sent to a host a browser may read differently from PHP (a user part, a backslash), or to another scheme or port than the client's
        foreach ([
            'http://someone@client.example.com/callback',
            'http://client.example.com/\\callback',
            'https://client.example.com/callback',
            'http://client.example.com:8080/callback',
            'http://client.example.com/callback#fragment',
        ] as $address) {
            $answer = $this->approve($this->request($this->profileOf('ada')), ['redirect_uri' => $address]);

            $this->assertSame(400, $answer->status, $address);
            $this->assertStringNotContainsString('code=', (string) $answer->header('Location'));
        }
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
    }

    public function testTheSignInPageDoesNotEchoMarkupFromTheRefusedAddress(): void
    {
        $fields = $this->request('http://elsewhere.example/"><b>markup</b>');

        $answer = $this->site()->request('GET', 'indieauth/auth?' . http_build_query($fields), ['Cookie' => $this->cookie]);

        $this->assertSame(403, $answer->status);
        $this->assertStringNotContainsString('<b>', $answer->body);
    }

    public function testTheSitesAddressPostedAsMeYieldsACodeForTheMembersOwnAddress(): void
    {
        $own = $this->profileOf('ada');

        $answer = $this->approve($this->request($this->baseUrl()));

        $this->assertSame(302, $answer->status);
        $this->assertSame(1, preg_match('#[?&]code=([0-9a-f.-]+)&state=[^&]*&me=(\S+)$#', (string) $answer->header('Location'), $m), (string) $answer->header('Location'));
        $this->assertSame($own, urldecode($m[2]));
        $this->assertSame(1, $this->codesOf('ada'));
    }

    /**
     * Catches: a leaked API key being used to mint an app sign-in code (and, redeemed, a long-lived token) without the member approving in a browser.
     */
    public function testASignedRequestCannotMintASignInCode(): void
    {
        $key = $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getAPIkey();');
        $this->assertIsString($key);
        $fields = $this->request($this->profileOf('ada'));

        $answer = $this->site()->request('POST', 'indieauth/approve', self::signedHeadersFor('ada', $key, '/indieauth/approve'), $fields);

        $this->assertSame(403, $answer->status);
        $this->assertStringNotContainsString('code=', $answer->body);
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
    }

    /**
     * Catches: someone who is not signed in, holding a valid form token, being given a code (or an answer that suggests the approval went through).
     */
    public function testSomeoneNotSignedInCannotApproveEvenWithAFormToken(): void
    {
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $fields = $this->request($this->profileOf('ada'));

        $answer = $this->site()->request('POST', 'indieauth/approve', ['Cookie' => $cookie], $fields + self::formToken($form->body, 'session/login'));

        $this->assertSame(403, $answer->status);
        $this->assertStringNotContainsString('code=', (string) $answer->header('Location'));
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
        $this->assertSame(0, $this->codesOf('bob'), 'and none for anyone else');
    }

    /**
     * Catches: the redirect to the app being cached, losing a query string the app registered, or letting a `state` add parameters or a fragment.
     */
    public function testTheRedirectToTheAppIsNotCachedKeepsItsQueryAndEncodesTheState(): void
    {
        $state = "a&code=evil#frag\r\nX-Injected: 1 \u{e9}\u{4e2d}";
        $fields = ['state' => $state, 'redirect_uri' => 'http://client.example.com/callback?x=1'] + $this->request($this->profileOf('ada'));

        $answer = $this->approve($fields);

        $this->assertSame(302, $answer->status);
        $location = (string) $answer->header('Location');
        $this->assertStringStartsWith('http://client.example.com/callback?x=1&code=', $location);
        $this->assertStringNotContainsString('#', $location);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x20\x7f-\xff]/', $location, 'nothing but encoded text');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null, 'the state comes back whole');
        $this->assertSame('1', $query['x'] ?? null);
        $this->assertMatchesRegularExpression('/\bno-store\b/', (string) $answer->header('Cache-Control'));
        $this->assertSame(1, substr_count($location, 'code='), 'one code only');
    }

    /**
     * Catches: a field that is not text (`me[]=...`, a list for the PKCE parameters) getting past the checks that refuse the same value as text.
     */
    public function testAFieldThatIsNotTextIsRefusedAsTheSameValueWouldBe(): void
    {
        $own = $this->profileOf('ada');
        $this->assertSame(403, $this->approve($this->request($own), ['me' => [$own]])->status, 'me');
        $this->assertSame(400, $this->approve($this->request($own), ['client_id' => ['http://client.example.com/']])->status, 'client_id');
        $this->assertSame(400, $this->approve($this->request($own), ['redirect_uri' => ['http://client.example.com/callback']])->status, 'redirect_uri');
        $this->assertSame(400, $this->approve($this->request($own), ['code_challenge' => [str_repeat('a', 43)], 'code_challenge_method' => ['S256']])->status, 'code_challenge');
        $this->assertSame(0, $this->codesOf('ada'), 'no code is stored');
    }
}
