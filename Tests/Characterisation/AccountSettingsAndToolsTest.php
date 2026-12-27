<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The account settings (`/account/settings/`) and the tools page's API key (`/account/settings/tools/`) over HTTP, on a site of each test's own (each save
 * changes it). The current password an address or a password change asks for, and its throttle, are held by `AccountSettingsCurrentPasswordTest`; what the
 * page says to each kind of input is held by `Tests\Unit\Http\Controller\Account\AccountPagesTest`. This test holds what the real store keeps.
 *
 * The member is Carol (`member`); the tools page is Bob's (`owner`). Every password here is a made-up value, and no answer may hold one.
 */
final class AccountSettingsAndToolsTest extends PermalinkSiteCase
{
    private const WEAK_PASSWORD = 'qz7xk';

    /** A form token that is no session's. */
    private const WRONG_TOKEN = '0000000000000000000000000000000000000000000000000000000000000000';

    private const BOB_KEY = 'bob-made-up-api-key-for-the-tools-page';

    /** Says the site needs no posts of Bob's content types, so it is seeded faster. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * Posts the account settings form as the member with the given fields, checks it redirects and prints no password, and returns the answer.
     *
     * @param array<string, string> $fields The form fields to send, by name, besides the form token.
     */
    private function save(string $case, array $fields): SiteResponse
    {
        $answer = $this->site()->request('POST', '/account/settings/', $this->asViewer('member', ['Referer' => $this->baseUrl() . 'account/settings/']), ['__bTk' => $this->tokenOf('member')] + $fields);
        $this->assertSame(302, $answer->status, $case);
        $this->assertNoPassword($answer, $case);

        return $answer;
    }

    /** Fails if the answer's body or any header line holds one of the passwords the tests use. */
    private function assertNoPassword(SiteResponse $answer, string $case): void
    {
        foreach ([self::PASSWORD, self::WEAK_PASSWORD] as $password) {
            $this->assertStringNotContainsString($password, $answer->body, $case . ' prints a password');
            $this->assertStringNotContainsString($password, implode("\n", $answer->lines), $case . ' has a password in a header');
        }
    }

    /** A stored field of a member. */
    private function stored(string $handle, string $field): string
    {
        return (string) $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u ? (string) $u->' . $field . ' : null;');
    }

    /**
     * Catches: a name, time zone or handle not stored; an empty save wiping the name; an address another member has, or one that is no address, being
     * stored, or ending the save of the rest; a refused address said to be saved; a password the site refuses being set.
     */
    public function testTheAccountSettingsAreStoredAndARefusedFieldLeavesTheRestSaved(): void
    {
        $this->seedPermalinkContent();
        $own = self::PASSWORD;

        // the name and the time zone alone ask for no password; the address is the stored one, as the form posts it
        $this->save('the name', ['name' => 'Carol Renamed', 'handle' => 'carol', 'email' => 'carol@example.com', 'timezone' => '']);
        $this->assertSame('Carol Renamed', $this->stored('carol', 'title'));
        $this->save('the time zone', ['name' => 'Carol Renamed', 'timezone' => 'Europe/London']);
        $this->assertSame('Europe/London', $this->stored('carol', 'timezone'));

        // nothing posted but the token: the member's details are kept as they are
        $this->site()->request('POST', '/account/settings/', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')]);
        $this->assertSame('Carol Renamed', $this->stored('carol', 'title'), 'an empty save keeps the name');
        $this->assertSame('carol@example.com', $this->stored('carol', 'email'), 'an empty save keeps the address');

        $this->save('the handle', ['name' => 'Carol Renamed', 'handle' => 'caroltwo']);
        $this->assertSame('caroltwo', $this->stored('caroltwo', 'handle'));

        // an address another member has, and one that is no address: the rest of the form is saved, and the next page says one was refused and the rest saved
        // (the messages of the saves above wait for a page: it uses them up)
        $this->site()->request('GET', '/account/settings/', $this->asViewer('member'));
        foreach (['a taken address' => ['Carol Taken', 'bob@example.com'], 'an address that is none' => ['Carol Invalid', 'not an address']] as $case => [$name, $email]) {
            $this->save($case, ['name' => $name, 'email' => $email, 'current_password' => $own]);
            $this->assertSame('carol@example.com', $this->stored('caroltwo', 'email'), $case . ' is not stored');
            $this->assertSame($name, $this->stored('caroltwo', 'title'), 'the name beside ' . $case . ' is');
            $next = $this->site()->request('GET', '/account/settings/', $this->asViewer('member'));
            $this->assertNoPassword($next, 'the page after ' . $case);
            $this->assertSame(1, substr_count($next->body, 'idno-message-danger'), $case . ' is said to be refused');
            $this->assertSame(1, substr_count($next->body, 'idno-message-info'), 'what was saved beside ' . $case . ' is said to be saved');
        }

        $hash = $this->stored('caroltwo', 'password');
        $this->save('a weak password', ['name' => 'Carol Invalid', 'password' => self::WEAK_PASSWORD, 'current_password' => $own]);
        $this->assertSame($hash, $this->stored('caroltwo', 'password'), 'a password the site refuses is not set');
    }

    /**
     * Catches: the API key handed to a script that does not carry the session's form token (another site's page making the member's browser ask), cached, or
     * printed in the tools page; and revoking it not replacing it.
     */
    public function testTheApiKeyIsGivenOnlyToAScriptWithTheFormTokenAndCanBeRevoked(): void
    {
        $this->seedPermalinkContent();
        $this->runInSite('$u = \Idno\Entities\User::getByHandle(\'bob\'); $u->apikey = ' . $this->literal(self::BOB_KEY) . '; return $u->save(true);');
        $script = $this->asViewer('owner', ['X-Requested-With' => 'XMLHttpRequest']);
        $token = $this->tokenOf('owner');

        $answer = $this->site()->request('GET', '/account/settings/tools/?__bTk=' . $token, $script);
        $this->assertSame(200, $answer->status);
        $this->assertSame(self::BOB_KEY, json_decode($answer->body, true), 'a script that carries the form token is given the key');
        $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'));
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'));
        $this->assertSame(['private, no-store'], $answer->lines('cache-control'), 'the key is never cached');

        foreach (['no token' => '', 'a wrong token' => '?__bTk=' . self::WRONG_TOKEN] as $case => $query) {
            $answer = $this->site()->request('GET', '/account/settings/tools/' . $query, $script);
            $this->assertSame(403, $answer->status, $case);
            $this->assertStringNotContainsString(self::BOB_KEY, $answer->body, $case . ' gives the key');
            $this->assertStringNotContainsString(self::BOB_KEY, implode("\n", $answer->lines), $case . ' gives the key in a header');
        }

        $page = $this->site()->request('GET', '/account/settings/tools/', $this->asViewer('owner'));
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString(self::BOB_KEY, $page->body, 'the tools page prints the API key');

        $revoke = $this->site()->request('POST', '/account/settings/tools/', $this->asViewer('owner', ['Referer' => $this->baseUrl() . 'account/settings/tools/']), ['__bTk' => $token, '_method' => 'revoke']);
        $this->assertSame(302, $revoke->status);
        $this->assertStringNotContainsString(self::BOB_KEY, $revoke->body . implode("\n", $revoke->lines), 'the revoke prints the old key');
        $fresh = $this->stored('bob', 'apikey');
        $this->assertNotSame('', $fresh, 'revoking makes a new key');
        $this->assertNotSame(self::BOB_KEY, $fresh, 'revoking replaces the key');
        $this->assertSame($fresh, json_decode($this->site()->request('GET', '/account/settings/tools/?__bTk=' . $token, $script)->body, true), 'the script is given the new key');
    }
}
