<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\MailsAlerts;

/**
 * What a post's permalink does with a POST (an edit) and a DELETE, in each form they are made in: a browser's with and without the form token, a script's,
 * a request for data and a signed one; where each is sent after; and the methods the permalink does not take. Who may delete a post is
 * PermalinkDeleteAccessTest's, and what a refused write stores or fetches PermalinkWriteAccessTest's. Each test starts a site of its own, because the
 * requests change it.
 */
final class PermalinkWritesTest extends PermalinkSiteCase
{
    use MailsAlerts;

    /** Bob's public note (`PermalinkSiteCase`). */
    private const NOTE_ID = '00000000000040008000000000000041';

    /** The note the tests delete: Bob's, with a fixed id. */
    private const DISPOSABLE = '00000000000040008000000000000051';

    private const TEXT = 'Bob publishes a note anyone can read.';

    protected function setUp(): void
    {
        parent::setUp();
        // the site has an address for the alert of a failure, so that "nobody is mailed" can fail
        $this->mailAlertsToAnAdministrator();
    }

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PermalinkWritesTest records no answer.');
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    private function note(): string
    {
        return '/' . $this->seedPermalinkContent()['bob-public'];
    }

    /** The stored words of a post, or null when it is not stored. */
    private function bodyOf(string $id): ?string
    {
        $body = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . '); return $r === null ? null : (string) ($r[\'body\'] ?? \'\');');

        return $body === null ? null : (string) $body;
    }

    /** The mail the site has sent since the last call, as a list (the log is emptied). */
    private function mailLog(): array
    {
        $log = json_decode($this->site()->request('GET', '/_test/mail/log')->body, true);
        $this->assertIsArray($log);

        return $log;
    }

    /** Writes Bob's disposable note (again, after a test deleted it) and returns its address. */
    private function disposableNote(): string
    {
        $this->seedPermalinkContent();
        $path = $this->runInSite(<<<'PHP'
        $bob = \Idno\Entities\User::getByHandle('bob');
        $note = new \IdnoPlugins\Status\Status();
        $note->_id = '00000000000040008000000000000051';
        $note->body = 'Bob writes a note to be deleted.';
        $note->setOwner($bob);
        $note->setAccess('PUBLIC');
        $note->setPublishStatus('published');
        $note->created = (int) strtotime('2026-03-16 12:00:00 UTC');
        $note->setSlugResilient('Bob writes a note to be deleted.');
        if (!$note->save(true)) {
            throw new \RuntimeException('not saved');
        }

        return substr($note->getURL(), strlen(\Idno\Core\Idno::site()->config()->getURL()));
        PHP);
        $this->assertIsString($path);

        return '/' . $path;
    }

    /**
     * Catches: a write that another site makes a member's browser send (no form token) changing or deleting a post, a refused DELETE drawn as a server
     * error that mails the administrator, or a method the permalink does not take doing anything.
     */
    public function testAWriteWithoutTheFormTokenChangesNothingAndIsNotReported(): void
    {
        $note = $this->note();
        $elsewhere = ['Referer' => $this->baseUrl() . 'somewhere/else'];
        $posts = [
            'a visitor' => [$note, 'visitor', []],
            'the owner' => [$note, 'owner', []],
            'the owner, from another page' => [$note, 'owner', $elsewhere],
            'the owner, asking for data' => [$note . '?_t=json', 'owner', []],
        ];
        foreach ($posts as $who => [$path, $viewer, $headers]) {
            $answer = $this->site()->request('POST', $path, $this->asViewer($viewer, $headers), ['body' => 'Changed with no token.']);
            $this->assertSame(302, $answer->status, $who);
            $this->assertStringStartsWith($this->baseUrl(), (string) $answer->header('Location'), $who);
        }
        $this->assertSame(403, $this->site()->request('POST', $note, $this->asViewer('owner', ['X-Requested-With' => 'XMLHttpRequest']), ['body' => 'Changed with no token.'])->status, 'a script\'s POST');
        $this->assertSame(self::TEXT, $this->bodyOf(self::NOTE_ID), 'a POST with no form token changes nothing');

        $disposable = $this->disposableNote();
        $this->mailLog();
        foreach (['owner', 'visitor'] as $viewer) {
            $answer = $this->site()->request('DELETE', $disposable, $this->asViewer($viewer, ['Referer' => $this->baseUrl()]));
            $this->assertSame(403, $answer->status, $viewer . '\'s DELETE');
            $this->assertStringNotContainsString('{main}', $answer->body, $viewer . ': no trace of an exception');
            $this->assertSame([], $this->mailLog(), $viewer . ': nobody is mailed');
        }
        $this->assertStringNotContainsString('timed out', $this->serverLogContents(), 'nothing is reported');
        $this->assertNotNull($this->bodyOf(self::DISPOSABLE), 'a DELETE with no form token deletes nothing');

        $token = $this->tokenOf('owner');
        foreach ([['PUT', $note . '?__bTk=' . $token, 'owner'], ['PUT', $note, 'owner'], ['PUT', $note, 'visitor'], ['PATCH', $note . '?__bTk=' . $token, 'owner'], ['PATCH', $note, 'visitor']] as [$method, $path, $viewer]) {
            $answer = $this->site()->request($method, $path, $this->asViewer($viewer), ['body' => 'Changed by ' . $method]);
            $this->assertSame(404, $answer->status, $method . ' by ' . $viewer);
            $this->assertSame([], $this->mailLog(), $method . ' by ' . $viewer . ': nobody is mailed');
        }
        $this->assertSame(self::TEXT, $this->bodyOf(self::NOTE_ID), 'a method the permalink does not take changes nothing');
    }

    /** The owner's and an administrator's edit is saved and sends them to the post, whatever page they came from; a script's is answered where it is. */
    public function testAnEditIsSavedAndSentToThePost(): void
    {
        $note = $this->note();
        $post = $this->baseUrl() . ltrim($note, '/');
        $edits = [
            'the owner, from another page' => ['owner', $note, ['Referer' => 'https://elsewhere.example/page'], 'Bob changes his note.', $post],
            'an administrator' => ['admin', $note, [], 'Ada changes Bob\'s note.', $post],
            'the owner, asking for data' => ['owner', $note . '?_t=json', [], 'Bob changes it, as JSON.', $post . '?_t=json'],
            'a script of the owner\'s' => ['owner', $note, ['X-Requested-With' => 'XMLHttpRequest'], 'Bob changes it by XHR.', null],
        ];
        foreach ($edits as $who => [$viewer, $path, $headers, $text, $location]) {
            $answer = $this->site()->request('POST', $path, $this->asViewer($viewer, $headers), ['__bTk' => $this->tokenOf($viewer), 'body' => $text]);
            $this->assertSame($location === null ? 200 : 302, $answer->status, $who);
            $this->assertSame($location, $answer->header('Location'), $who);
            $this->assertSame($text, $this->bodyOf(self::NOTE_ID), $who . ': the edit is saved');
        }
        $read = $this->site()->request('GET', $note);
        $this->assertStringContainsString('Bob changes it by XHR.', $read->body, 'the page shows the edit');
    }

    /**
     * Another member's edit is refused, wherever they came from; a post that is not there, and one the member may not read, are answered alike. A delete of
     * the owner's is saved and sends them home.
     */
    public function testAnEditOfAnotherMembersOrAMissingPostIsRefusedAndADeleteSendsTheOwnerHome(): void
    {
        $note = $this->note();
        foreach (['from the post' => [], 'from another page of the site' => ['Referer' => $this->baseUrl() . 'somewhere/else'], 'from another site' => ['Referer' => 'https://elsewhere.example/page']] as $where => $headers) {
            $answer = $this->site()->request('POST', $note, $this->asViewer('member', $headers), ['__bTk' => $this->tokenOf('member'), 'body' => 'Carol changes it.']);
            $this->assertSame(403, $answer->status, 'another member, ' . $where);
        }
        $this->assertSame(self::TEXT, $this->bodyOf(self::NOTE_ID), 'another member changes nothing');

        $missing = $this->site()->request('POST', '/2026/no-such-slug-here', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => 'x']);
        $hidden = $this->site()->request('POST', '/' . $this->seedPermalinkContent()['bob-owner'], $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => 'x']);
        $this->assertSame(302, $missing->status, 'a post that is not there');
        $this->assertSame($this->baseUrl(), $missing->header('Location'), 'a post that is not there');
        $this->assertSame([$missing->status, $missing->header('Location')], [$hidden->status, $hidden->header('Location')], 'a post the member may not read is answered as one that is not there');
        $this->assertSame('Bob keeps a note to himself.', $this->bodyOf('00000000000040008000000000000043'));

        foreach (['owner', 'admin'] as $viewer) {
            $answer = $this->site()->request('DELETE', '/2026/no-such-slug-here?__bTk=' . $this->tokenOf($viewer), $this->asViewer($viewer, ['Referer' => $this->baseUrl()]));
            $this->assertSame([302, $this->baseUrl()], [$answer->status, $answer->header('Location')], $viewer . '\'s delete of a post that is not there');
        }
        $answer = $this->site()->request('DELETE', $this->disposableNote() . '?__bTk=' . $this->tokenOf('owner'), $this->asViewer('owner', ['Referer' => $this->baseUrl()]));
        $this->assertSame([302, $this->baseUrl()], [$answer->status, $answer->header('Location')], 'the owner\'s delete');
        $this->assertNull($this->bodyOf(self::DISPOSABLE), 'the owner deleted the post');
        $answer = $this->site()->request('DELETE', $this->disposableNote() . '?_t=json&__bTk=' . $this->tokenOf('owner'), $this->asViewer('owner'));
        $this->assertSame([302, $this->baseUrl() . '?_t=json'], [$answer->status, $answer->header('Location')], 'the owner\'s delete, asking for data');
        $this->assertNull($this->bodyOf(self::DISPOSABLE));
    }

    /** A signed request needs no form token: the owner's edit and delete are done and told where to go as data; another member's are refused as data. */
    public function testASignedWriteIsAnsweredAsData(): void
    {
        $note = $this->note();
        $post = $this->baseUrl() . ltrim($note, '/');
        foreach ([$note => 'Bob changes it, signed.', $note . '?_t=json' => 'Bob changes it, signed, as JSON.'] as $path => $text) {
            $answer = $this->site()->request('POST', $path, self::signedHeadersFor('bob', $this->bobsKey(), $path), ['body' => $text]);
            $this->assertSame(200, $answer->status, $path);
            $this->assertSame('application/json', $answer->header('Content-Type'), $path);
            $this->assertSame(['location' => $post . '?_t=json'], $answer->json(), $path);
            $this->assertSame($text, $this->bodyOf(self::NOTE_ID), $path . ': the edit is saved');
        }
        $missing = '/2026/no-such-slug-here';
        $answer = $this->site()->request('POST', $missing, self::signedHeadersFor('bob', $this->bobsKey(), $missing), ['body' => 'x']);
        $this->assertSame(['location' => $this->baseUrl() . '?_t=json'], $answer->json(), 'a post that is not there');

        $disposable = $this->disposableNote() . '?x=1';
        $answer = $this->site()->request('DELETE', $disposable, self::signedHeadersFor('bob', $this->bobsKey(), $disposable));
        $this->assertSame(200, $answer->status, 'the owner\'s signed delete');
        $this->assertSame(['location' => $this->baseUrl() . '?_t=json'], $answer->json(), 'the owner\'s signed delete');
        $this->assertNull($this->bodyOf(self::DISPOSABLE), 'the signed delete deleted the post');

        $carol = $this->storedKeyOf('carol');
        $answer = $this->site()->request('POST', $note, self::signedHeadersFor('carol', $carol, $note), ['body' => 'Carol changes it, signed.']);
        $this->assertSame(403, $answer->status, 'another member\'s signed edit');
        $this->assertSame('application/json', $answer->header('Content-Type'), 'another member\'s signed edit is refused as data');
        $this->assertSame('Bob changes it, signed, as JSON.', $this->bodyOf(self::NOTE_ID), 'another member\'s signed edit changes nothing');
    }
}
