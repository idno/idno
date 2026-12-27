<?php

declare(strict_types=1);

namespace Tests\Kernel\Security;

use Tests\Support\PrivateSiteTestCase;

/**
 * Who a browser session signs in is named by the member's record id, and by nothing else. Each case writes the session through the site's own
 * session storage (files on SQLite, the rows of `idno_sessions` on MySQL), then makes a request with its cookie.
 */
final class SessionIdentityTest extends PrivateSiteTestCase
{
    /**
     * Catches: an old-shaped session, or one a bug filled with a public id, signing someone in.
     */
    public function testASessionHoldingTheOldKeySignsNobodyIn(): void
    {
        $this->registerUser('root');
        $publicId = $this->addUser('ada');
        $id = $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $this->assertIsString($id);

        // the control: the new key with the member's id signs the member in, so a refusal below is the key's and not the way the session was made
        $this->assertSame(200, $this->settingsAs($this->sessionHolding('user_id', $id))->status, 'a session that holds the member\'s id signs them in');

        $visitors = [
            'the key an earlier release wrote, with the public id it held' => $this->sessionHolding('user_uuid', $publicId),
            'the key an earlier release wrote, with the id' => $this->sessionHolding('user_uuid', $id),
            'the new key with the public id' => $this->sessionHolding('user_id', $publicId),
            'the new key with an id that names nothing' => $this->sessionHolding('user_id', 'no-such-record'),
        ];
        foreach ($visitors as $case => $cookie) {
            $this->assertSame(403, $this->settingsAs($cookie)->status, $case . ': a visitor');
            $this->assertNull($this->site()->request('GET', '_test/whoami', ['Cookie' => $cookie])->json()['id'], $case . ': Security names nobody');
        }
    }

    /**
     * Catches: a member who signs in being a visitor on the next request, or a post made after signing in belonging to nobody or to another member.
     */
    public function testSigningInKeepsTheMemberAcrossRequestsAndPostsAsThem(): void
    {
        $this->registerUser('root');
        $this->addUser('ada');
        $cookie = $this->loginCookie('ada', 'correct-horse-battery-9');

        $this->assertSame('ada', $this->site()->request('GET', '_test/whoami', ['Cookie' => $cookie])->json()['handle']);
        $this->assertSame(200, $this->settingsAs($cookie)->status, 'and on the request after');
        $this->publishStatus($cookie, 'written by ada');

        $owner = $this->runInSite('$p = \IdnoPlugins\Status\Status::getOne(["body" => "written by ada"]); return $p ? $p->getOwner()->getHandle() : null;');
        $this->assertSame('ada', $owner, 'the post belongs to the member who signed in');
    }

    /**
     * Catches: a record that is not a member (a post) signing someone in as itself, because the session's id was looked up as any record.
     */
    public function testASessionHoldingTheIdOfAPostSignsNobodyIn(): void
    {
        $this->registerUser('root');
        $postId = $this->runInSite('$p = new \IdnoPlugins\Status\Status(); $p->body = "a note"; $p->setAccess("PUBLIC"); $p->save(true); return $p->getID();');
        $this->assertIsString($postId);

        $cookie = $this->sessionHolding('user_id', $postId, 'root');

        $this->assertSame(403, $this->settingsAs($cookie)->status);
        $this->assertNull($this->site()->request('GET', '_test/whoami', ['Cookie' => $cookie])->json()['id']);
    }

    /** Requests the account settings page with the given session cookie. */
    private function settingsAs(string $cookie): \Tests\Characterisation\SiteResponse
    {
        return $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie]);
    }

    /**
     * A session the site's own storage holds, with `$key` set to `$value` (and the fingerprint of the password of the member `$handle`, so that a session
     * that is refused is refused for its key).
     */
    private function sessionHolding(string $key, string $value, string $handle = 'ada'): string
    {
        $session = $this->runInSite('
            $_SESSION[' . $this->literal($key) . '] = ' . $this->literal($value) . ';
            $_SESSION["password_fingerprint"] = hash("sha256", (string) \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->password_generation);
            $id = session_id();
            session_write_close();
            return $id;
        ');
        $this->assertIsString($session);
        $this->assertNotSame('', $session);

        return (string) \Idno\Core\Idno::site()->config()->sessionname . '=' . $session;
    }
}
