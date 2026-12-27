<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The delete of an annotation (a POST to the post's `annotation/delete?permalink=` or to `annotations/<id>/delete`) by the post's owner and an
 * administrator, in each form it is asked in, and the requests it refuses: no form token, a method it does not take, an annotation or a post that is not
 * there. Who else may delete an annotation (its author, and nobody who only claims to be) is AnnotationAuthorDeleteTest's. Each test starts a site of its
 * own, because the requests change it.
 */
final class AnnotationDeleteTest extends PermalinkSiteCase
{
    /** Bob's note with a reply, a like, a mention and a share (`PermalinkSiteCase`). */
    private const NOTE_ID = '0000000000004000800000000000006b';

    /** The path of Bob's annotated note, with a leading slash. */
    private function note(): string
    {
        return '/' . $this->seedPermalinkContent()['bob-annotated'];
    }

    /** The address the note's annotation of the given name is stored under (the name is hashed into the key). */
    private function keyOf(string $name): string
    {
        return $this->baseUrl() . ltrim($this->note(), '/') . '/annotations/' . md5($name);
    }

    /** The path that deletes the annotation with the given permalink, in the form where the permalink is a query value. */
    private function byPermalink(string $permalink): string
    {
        return $this->note() . '/annotation/delete?permalink=' . \Idno\Core\Webservice::base64UrlEncode($permalink);
    }

    /** @return list<string> the keys of the note's annotations, of every kind */
    private function stored(): array
    {
        $keys = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal(self::NOTE_ID) . ');'
        . ' $keys = []; foreach ((array) ($r[\'annotations\'] ?? []) as $list) { foreach (array_keys((array) $list) as $k) { $keys[] = (string) $k; } } sort($keys); return $keys;');
        $this->assertIsArray($keys);

        return $keys;
    }

    /** Sends a request as the post's owner, with the owner's form token in the body unless $token is false. */
    private function asOwner(string $method, string $path, array $headers = [], bool $token = true): SiteResponse
    {
        return $this->site()->request($method, $path, $this->asViewer('owner', $headers), $token ? ['__bTk' => $this->tokenOf('owner')] : []);
    }

    /** Catches: an annotation deleted by another site that makes a member's browser post to the address, or by a method or an address the delete does not take. */
    public function testARefusedDeleteChangesNothing(): void
    {
        $this->note();
        $before = $this->entitiesFingerprint();
        $like = $this->byPermalink($this->keyOf('like'));

        foreach (['visitor', 'owner'] as $viewer) {
            $answer = $this->site()->request('POST', $like, $this->asViewer($viewer), []);
            $this->assertSame(302, $answer->status, $viewer . ' with no form token');
            $this->assertStringStartsWith($this->baseUrl(), (string) $answer->header('Location'), $viewer . ' with no form token');
        }
        $this->assertSame($before, $this->entitiesFingerprint(), 'a POST with no form token deletes nothing');

        foreach (['GET' => null, 'PUT' => ['__bTk' => $this->tokenOf('owner')], 'DELETE' => null] as $method => $body) {
            $this->assertSame(404, $this->site()->request($method, $like, $this->asViewer('owner'), $body)->status, $method);
        }
        $override = $this->asOwner('POST', $like, ['X-HTTP-Method-Override' => 'DELETE']);
        $this->assertSame(404, $override->status, 'a POST that asks to be handled as a DELETE: the page takes POST alone, as the real method and the one the header names');
        $this->assertSame($before, $this->entitiesFingerprint(), 'a method the delete does not take deletes nothing');

        // an annotation that is not there, by either address, and the delete of a post that is not there
        foreach ([$this->byPermalink('https://x.example/nothing'), $this->note() . '/annotations/' . md5('nothing') . '/delete'] as $path) {
            $answer = $this->asOwner('POST', $path);
            $this->assertSame(302, $answer->status, $path);
            $this->assertSame($this->baseUrl() . ltrim($this->note(), '/') . '#comments', $answer->header('Location'), $path);
        }
        $this->assertSame(410, $this->asOwner('POST', '/2026/no-such-slug-here/annotation/delete?permalink=' . \Idno\Core\Webservice::base64UrlEncode('https://x.example/a'))->status, 'a post that is not there');
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing that is not there deleted anything');
    }

    /** The owner deletes an annotation at either address and an administrator one on a post that is not theirs; each is sent to the post's comments. */
    public function testTheOwnerAndAnAdministratorDeleteAnAnnotation(): void
    {
        $comments = $this->baseUrl() . ltrim($this->note(), '/') . '#comments';
        $all = $this->stored();
        $this->assertContains($this->keyOf('like'), $all);

        $answer = $this->asOwner('POST', $this->byPermalink($this->keyOf('like')));
        $this->assertSame(302, $answer->status);
        $this->assertSame($comments, $answer->header('Location'));
        $this->assertSame(array_values(array_diff($all, [$this->keyOf('like')])), $this->stored(), 'the like is deleted, and nothing else');

        $before = $this->entitiesFingerprint();
        $again = $this->asOwner('POST', $this->byPermalink($this->keyOf('like')));
        $this->assertSame(302, $again->status, 'a delete of what was deleted');
        $this->assertSame($before, $this->entitiesFingerprint(), 'a delete of what was deleted changes nothing');

        $this->asOwner('POST', $this->note() . '/annotations/' . md5('reply') . '/delete');
        $this->assertNotContains($this->keyOf('reply'), $this->stored(), 'by the address of its own id');

        $json = $this->asOwner('POST', $this->byPermalink($this->keyOf('mention')) . '&_t=json');
        $this->assertSame(302, $json->status);
        $this->assertSame($this->baseUrl() . ltrim($this->note(), '/') . '?_t=json', $json->header('Location'), 'a request for data is sent to the post\'s data');
        $this->assertNotContains($this->keyOf('mention'), $this->stored());

        $answer = $this->site()->request('POST', $this->byPermalink($this->keyOf('share')), $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin')]);
        $this->assertSame($comments, $answer->header('Location'), 'an administrator');
        $this->assertSame([], $this->stored(), 'an administrator deletes an annotation on a post of another member');
    }

    /** A signed request is told where to go as data, and a script's request is answered with no redirect; both delete. */
    public function testASignedAndAScriptsDeleteAreAnsweredAsData(): void
    {
        $signed = $this->byPermalink($this->keyOf('mention'));
        $answer = $this->site()->request('POST', $signed, self::signedHeadersFor('bob', $this->bobsKey(), $signed), []);
        $this->assertSame(200, $answer->status);
        $this->assertSame('application/json', $answer->header('Content-Type'));
        $this->assertSame(['location' => $this->baseUrl() . ltrim($this->note(), '/') . '?_t=json'], $answer->json());
        $this->assertNotContains($this->keyOf('mention'), $this->stored(), 'the signed request deleted it');

        $answer = $this->asOwner('POST', $this->byPermalink($this->keyOf('share')), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $answer->status);
        $this->assertNull($answer->header('Location'), 'a script is not redirected');
        $this->assertNotContains($this->keyOf('share'), $this->stored(), 'the script\'s request deleted it');
    }
}
