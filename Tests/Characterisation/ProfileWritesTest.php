<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * What a profile's address does with a POST (the profile edit form, which posts to the profile's own address) and with a DELETE, over HTTP on a site of each
 * test's own (the requests change it): only the account's own member, with the session's form token or a signed request, changes the profile; nobody else,
 * an administrator included, does; and a DELETE of a profile's address deletes nothing. A POST to a profile nobody has is held by
 * `AccountDeletePagesAccessTest` and `Tests\Unit\Http\Controller\Profile\ProfileControllerTest`; a DELETE by an account's `/view/<id>` address by
 * `PermalinkDeleteAccessTest`.
 */
final class ProfileWritesTest extends ProfileSiteCase
{
    /** The boundary of the multipart bodies the edit form sends. */
    private const BOUNDARY = '----idno-profile-edit-boundary';

    private const XHR = ['X-Requested-With' => 'XMLHttpRequest'];

    /**
     * Says this test needs none of Bob's posts, so its site is seeded faster.
     */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * A multipart body as the edit form posts it, and the header that says so.
     *
     * @param array<string, string> $fields The text fields of the form, by name.
     * @param array{name: string, type: string, content: string}|null $avatar A picture to send as the `avatar` file (its file name, media type and bytes); null for none.
     *
     * @return array{array<string, string>, string} The request headers (the Content-Type with the boundary) and the body to send.
     */
    private static function multipart(array $fields, ?array $avatar = null): array
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        if ($avatar !== null) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"" . $avatar['name'] . "\"\r\nContent-Type: " . $avatar['type'] . "\r\n\r\n" . $avatar['content'] . "\r\n";
        }
        $body .= '--' . self::BOUNDARY . "--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body];
    }

    /**
     * The edit form posted by a viewer, with the token of their session unless `$token` says otherwise.
     *
     * @param string $viewer The signed-in account that posts the form.
     * @param array<string, string> $fields The text fields of the form, by name.
     * @param array<string, string> $headers Request headers to send besides those of the viewer and the multipart body.
     * @param string $path The page to post to.
     * @param string|null $token The form token to send; null for the viewer's own, an empty string for none.
     */
    private function edit(string $viewer, array $fields, array $headers = [], string $path = '/profile/bob', ?string $token = null): SiteResponse
    {
        [$type, $body] = self::multipart(($token === '' ? [] : ['__bTk' => $token ?? $this->tokenOf($viewer)]) + $fields);

        return $this->site()->request('POST', $path, $this->asViewer($viewer, $type + $headers), $body);
    }

    /** The name of an account, as the site stores it. */
    private function nameOf(string $handle): string
    {
        $name = $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getTitle();');
        $this->assertIsString($name);

        return $name;
    }

    /** Whether an account is stored. */
    private function stored(string $id): bool
    {
        return $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ') !== null;') === true;
    }

    /** Catches: a profile renamed by a request without the form token, by another member, by a visitor, by an administrator or by another member's signed request. */
    public function testNobodyButTheMemberChangesTheirProfile(): void
    {
        $this->seedProfiles();
        $this->assertSame('Bob Member', $this->nameOf('bob'));

        // with no form token: refused whoever posts, a script included
        $this->assertSame(302, $this->edit('owner', ['name' => 'Bob Without A Token'], [], '/profile/bob', '')->status, 'the owner without the token');
        $this->assertSame(302, $this->edit('visitor', ['name' => 'Bob Without A Token'], [], '/profile/bob', '')->status, 'a visitor without the token');
        $this->assertSame(403, $this->edit('owner', ['name' => 'Bob Without A Token'], self::XHR, '/profile/bob', '')->status, 'a script without the token');
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'nothing is stored without the token');

        // another member, with the token of their own session: sent back where they came from when it is the site, else home
        $answer = $this->edit('member', ['name' => 'Carol Renames Bob'], ['Referer' => $this->baseUrl() . 'somewhere/else']);
        $this->assertSame(302, $answer->status, 'another member');
        $this->assertSame($this->baseUrl() . 'somewhere/else', $answer->header('Location'), 'another member, from a page of the site');
        $answer = $this->edit('member', ['name' => 'Carol Renames Bob'], ['Referer' => 'https://elsewhere.example/page']);
        $this->assertSame($this->baseUrl(), $answer->header('Location'), 'another member, from another site: never sent there');
        $this->edit('member', ['name' => 'Carol Renames Bob'], self::XHR);
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'another member does not rename the account');

        // a visitor with the token of the session they were given
        $cookie = self::sessionCookie($this->site()->request('GET', '/'));
        [$type, $body] = self::multipart(['__bTk' => $this->tokenWith(['Cookie' => $cookie]), 'name' => 'A Visitor Renames Bob']);
        $this->site()->request('POST', '/profile/bob', $type + ['Cookie' => $cookie], $body);
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'a visitor does not rename the account');

        // an administrator does not edit another member's profile: an account is its member's own (`User::canEdit()`)
        $this->assertSame(302, $this->edit('admin', ['name' => 'Bob Edited By Ada'])->status, 'an administrator');
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'an administrator does not rename another member');

        // another member's signed request is told to go home, and changes nothing; a signed request for a profile nobody has finds none
        $answer = $this->site()->request('POST', '/profile/bob', self::signedHeadersFor('carol', $this->storedKeyOf('carol'), '/profile/bob'), ['name' => 'Carol Signed']);
        $this->assertSame(200, $answer->status, 'another member\'s signed request');
        $this->assertSame($this->baseUrl() . '?_t=json', $answer->json()['location'] ?? null, 'another member\'s signed request');
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'another member\'s signed request does not rename the account');
        $missing = '/profile/nobody-has-this-handle';
        $this->assertSame(404, $this->site()->request('POST', $missing, self::signedHeadersFor('bob', $this->bobsKey(), $missing), ['name' => 'x'])->status, 'a signed request for nobody\'s profile');

        // with the ActivityPub plugin on, the actor's address is the plugin's page, which takes no POST; and no page takes a PUT or a PATCH
        $this->assertSame(404, $this->edit('owner', ['name' => 'Bob By Actor'], [], '/actor/bob')->status, 'the actor\'s address');
        foreach (['PUT', 'PATCH'] as $method) {
            $answer = $this->site()->request($method, '/profile/bob?__bTk=' . $this->tokenOf('owner'), $this->asViewer('owner'), ['name' => 'Bob By ' . $method]);
            $this->assertSame(404, $answer->status, $method);
        }
        $this->assertSame('Bob Member', $this->nameOf('bob'), 'nothing renamed the account');
    }

    /** Catches: the member's own edit not stored, not sent to the profile, or stored only from one of the addresses and ways the form can be posted. */
    public function testTheMemberEditsTheirProfile(): void
    {
        $this->seedProfiles();

        // the name and the profile's fields are stored and the page forwards to the profile, whatever the Referer says
        $answer = $this->edit('owner', ['name' => 'Robert Member', 'profile[description]' => 'Robert writes about <b>things</b>.', 'profile[url][]' => 'https://example.org/robert'], ['Referer' => $this->baseUrl() . 'somewhere/else']);
        $this->assertSame(302, $answer->status);
        $this->assertSame($this->baseUrl() . 'profile/bob', $answer->header('Location'));
        $this->assertSame('Robert Member', $this->nameOf('bob'));
        $page = $this->site()->request('GET', '/profile/bob');
        $this->assertMatchesRegularExpression('~<a href="https://example\.org/robert" rel="me"\s+class="u-url"~', $page->body, 'the address is the profile\'s rel="me" link');
        $this->assertStringContainsString('Robert writes about', $page->body);

        // a form with no fields keeps the name
        $this->assertSame(302, $this->edit('owner', [])->status, 'no fields');
        $this->assertSame('Robert Member', $this->nameOf('bob'), 'a form with no fields keeps the name');

        $this->assertSame(200, $this->edit('owner', ['name' => 'Bob By Script'], self::XHR)->status, 'a script');
        $this->assertSame('Bob By Script', $this->nameOf('bob'), 'a script\'s edit');

        $answer = $this->edit('owner', ['name' => 'Bob As Json'], [], '/profile/bob?_t=json');
        $this->assertSame($this->baseUrl() . 'profile/bob?_t=json', $answer->header('Location'), 'the data form forwards to the profile\'s data');
        $this->assertSame('Bob As Json', $this->nameOf('bob'));

        $this->assertSame(302, $this->edit('owner', ['name' => 'Bob Friendly'], [], '/profile/bob/all')->status, 'the friendly address');
        $this->assertSame('Bob Friendly', $this->nameOf('bob'), 'the friendly address is the profile\'s too');

        // a signed request needs no token and carries no cookie: it is told where to go as JSON
        $answer = $this->site()->request('POST', '/profile/bob', self::signedHeadersFor('bob', $this->bobsKey(), '/profile/bob'), ['name' => 'Bob Signed']);
        $this->assertSame(200, $answer->status, 'a signed request');
        $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'));
        $this->assertSame($this->baseUrl() . 'profile/bob?_t=json', $answer->json()['location'] ?? null);
        $this->assertSame('Bob Signed', $this->nameOf('bob'), 'the signed edit was made');
    }

    /**
     * Catches: a DELETE of a profile's address deleting the account or the post whose id the address holds. A DELETE is no method of the profile: it is
     * the site's 404 page, whoever asks and however, and it deletes nothing. An account is deleted from Admin, Users, by an administrator's session only.
     */
    public function testADeleteOfAProfileDeletesNothing(): void
    {
        $ids = $this->seedProfiles()['ids'];
        $referer = ['Referer' => $this->baseUrl()];
        $targets = ['a handle' => 'bob', 'an account\'s id' => (string) $ids['carol'], 'another account\'s id' => (string) $ids['bob'], 'a post\'s id' => (string) $ids['bob-public']];
        foreach (['admin', 'owner', 'member'] as $viewer) {
            $token = $this->tokenOf($viewer);
            foreach ($targets as $what => $target) {
                foreach (['' => [], ' by a script' => self::XHR] as $how => $headers) {
                    $answer = $this->site()->request('DELETE', '/profile/' . $target . '?__bTk=' . $token, $this->asViewer($viewer, $referer + $headers));
                    $this->assertSame(404, $answer->status, $viewer . ', ' . $what . $how);
                    $this->assertSame([], $answer->lines('location'), $viewer . ', ' . $what . $how);
                }
            }
        }
        $this->assertSame(404, $this->site()->request('DELETE', '/profile/bob', $referer)->status, 'a visitor');
        $signed = '/profile/bob?x=1';
        $this->assertSame(404, $this->site()->request('DELETE', $signed, self::signedHeadersFor('bob', $this->bobsKey(), $signed))->status, 'a signed request');
        foreach (['carol', 'bob', 'bob-public'] as $id) {
            $this->assertTrue($this->stored((string) $ids[$id]), $id . ' is still there');
        }
    }

    /** Catches: the owner's picture not stored as the account's icon, or another member's upload stored on an account not theirs. */
    public function testTheOwnersAvatarIsStored(): void
    {
        $this->seedProfiles();
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $this->assertNotSame('', $png);
        [$type, $body] = self::multipart(['__bTk' => $this->tokenOf('owner'), 'name' => 'Bob Member'], ['name' => 'face.png', 'type' => 'image/png', 'content' => $png]);
        $answer = $this->site()->request('POST', '/profile/bob', $this->asViewer('owner', $type), $body);
        $this->assertSame(302, $answer->status);
        $this->assertStringContainsString('/profile/bob', (string) ($answer->lines('location')[0] ?? ''));
        $icon = $this->runInSite('return (string) (\Idno\Entities\User::getByHandle(\'bob\')->icon ?? \'\');');
        $this->assertNotSame('', $icon, 'the picture is the account\'s icon');
        // and another member's upload stores nothing
        [$type, $body] = self::multipart(['__bTk' => $this->tokenOf('member'), 'name' => 'Carol'], ['name' => 'face.png', 'type' => 'image/png', 'content' => $png]);
        $this->site()->request('POST', '/profile/ada', $this->asViewer('member', $type), $body);
        $this->assertSame('', $this->runInSite('return (string) (\Idno\Entities\User::getByHandle(\'ada\')->icon ?? \'\');'));
    }
}
