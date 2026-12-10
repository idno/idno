<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What a like or a reply on a post asks the site (`Idno\Legacy\LegacyAnnotations::byId()`, `annotate()` and `likeCount()`), each against the legacy
 * expression it wraps, on a site of the test's own: Bob's public note, and Carol, a member who may not edit it.
 */
final class LegacyAnnotationsTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $site = \Idno\Core\Idno::site();
    $makeUser = static function (string $handle): \Idno\Entities\User {
        $user = new \Idno\Entities\User();
        $user->handle = $handle;
        $user->email = $handle . '@example.com';
        $user->setTitle(ucfirst($handle));
        $user->setPassword('correct-horse-battery-9');
        $user->save(true);

        return $user;
    };
    $bob = $makeUser('bob');
    $carol = $makeUser('carol');
    $note = new \IdnoPlugins\Status\Status();
    $note->_id = '00000000000040008000000000000041';
    $note->body = 'Bob writes a note for everyone to read.';
    $note->setOwner($bob);
    $note->setAccess('PUBLIC');
    $note->setPublishStatus('published');
    $note->created = (int) strtotime('2026-03-14 12:00:00 UTC');
    $note->setSlugResilient('bob-writes-a-note');
    $note->save(true);
    $private = new \IdnoPlugins\Status\Status();
    $private->_id = '00000000000040008000000000000043';
    $private->body = 'Bob keeps a note to himself.';
    $private->setOwner($bob);
    $private->setAccess($bob->getUUID());
    $private->setPublishStatus('published');
    $private->created = (int) strtotime('2026-03-14 12:00:00 UTC');
    $private->setSlugResilient('bob-keeps-a-note');
    $private->save(true);
    $annotations = new \Idno\Legacy\LegacyAnnotations();
    PHP;

    // Catches: a like or reply landing on a post found differently from the way the site finds posts (one a visitor may not read, a non-post)
    public function testAPostIsFoundByItsIdAsTheSiteFindsIt(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        $site->session()->logUserOn($carol);

        return [
            'public' => [$annotations->byId($note->getID())?->getID(), \Idno\Common\Entity::getByID($note->getID())->getID()],
            'private' => [$annotations->byId($private->getID()), \Idno\Common\Entity::getByID($private->getID())],
            'none' => [$annotations->byId('https://nowhere.example/view/none'), \Idno\Common\Entity::getByID('https://nowhere.example/view/none')],
            'address' => $annotations->byId($note->getUUID()) === null,
            'count' => [$annotations->likeCount($note), (int) $note->countAnnotations('like')],
            'display' => [$annotations->displayUrl($note), $note->getDisplayURL()],
        ];
        PHP);

        $this->assertSame($answers['public'][1], $answers['public'][0]);
        $this->assertSame([false, false], [$answers['private'][0] === null ? false : true, (bool) $answers['private'][1]], 'what the finder hides, the adapter does not find');
        $this->assertSame([false, false], [$answers['none'][0] === null ? false : true, (bool) $answers['none'][1]]);
        $this->assertTrue($answers['address'], 'a post\'s public address, sent where its id belongs, names nothing');
        $this->assertSame([0, 0], $answers['count']);
        $this->assertSame($answers['display'][1], $answers['display'][0]);
    }

    // Catches: a like that is not marked as made here (so its author cannot take it back), a second like that adds instead of removing, and a like a webmention
    // sent in the member's name being taken for theirs
    public function testALikeIsAToggleOfTheMembersOwnLikeOnly(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        $site->session()->logUserOn($carol);
        $updates = [];
        $site->events()->addListener('updated', static function ($event) use (&$updates): void {
            $updates[] = $event->data()['annotations_only'] ?? null;
        });
        $fresh = static fn () => \Idno\Common\Entity::getByUUID($note->getUUID());

        // a like a webmention sent in Carol's name: not hers
        $note->addAnnotation('like', 'Carol', $carol->getURL(), '', '', 'https://elsewhere.example/likes/1', null, '', ['webmention_source' => 'https://elsewhere.example/likes/1'], false, false);
        $out = ['afterWebmention' => $annotations->likeCount($fresh())];
        $updates = [];

        $annotations->annotate($fresh(), 'like', '');
        $likes = $fresh()->getAnnotations('like');
        $out['afterFirst'] = count($likes);
        $out['madeHere'] = array_values(array_map(static fn ($like) => !empty($like['made_here']), $likes));
        $out['ownerUrls'] = array_values(array_unique(array_column($likes, 'owner_url')));
        $out['carolUrl'] = $carol->getURL();
        $updatesAfterFirst = count($updates);

        $annotations->annotate($fresh(), 'like', '');
        $likes = $fresh()->getAnnotations('like');
        $out['afterSecond'] = count($likes);
        $out['remaining'] = array_values(array_map(static fn ($like) => !empty($like['made_here']), $likes));
        $out['likeCount'] = $annotations->likeCount($fresh());
        $out['saves'] = [$updatesAfterFirst, count($updates) - $updatesAfterFirst];
        $out['annotationsOnly'] = $updates;

        return $out;
        PHP);

        $this->assertSame(1, $answers['afterWebmention']);
        $this->assertSame(2, $answers['afterFirst'], 'the member\'s own like is added beside the one a webmention sent in their name');
        $this->assertContains(true, $answers['madeHere'], 'the like is marked as made here');
        $this->assertSame(1, $answers['afterSecond'], 'the second like takes away exactly the member\'s own');
        $this->assertSame([false], $answers['remaining'], 'what is left is the webmention\'s, not made here');
        $this->assertSame(1, $answers['likeCount']);
        $this->assertSame([1, 1], $answers['saves'], 'one save for each like and for each unlike, though the member may not edit the post');
        $this->assertSame([true, true], $answers['annotationsOnly'], 'neither save changes the post: nothing is sent to other servers');
    }

    // Catches: a reply whose author fields come from the request rather than the signed-in member, or that is saved twice
    public function testAReplyIsStoredInTheMembersNameWithOneAnnotationOnlySave(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        $site->session()->logUserOn($carol);
        $updates = [];
        $site->events()->addListener('updated', static function ($event) use (&$updates): void {
            $updates[] = $event->data()['annotations_only'] ?? null;
        });
        $annotations->annotate($note, 'reply', 'Carol answers Bob.');
        $replies = \Idno\Common\Entity::getByUUID($note->getUUID())->getAnnotations('reply');
        $reply = reset($replies);

        return [
            'count' => count($replies),
            'reply' => $reply,
            'carol' => [$carol->getTitle(), $carol->getURL()],
            'updates' => $updates,
        ];
        PHP);

        $this->assertSame(1, $answers['count']);
        $this->assertSame('Carol answers Bob.', $answers['reply']['content']);
        $this->assertSame($answers['carol'][0], $answers['reply']['owner_name']);
        $this->assertSame($answers['carol'][1], $answers['reply']['owner_url']);
        $this->assertTrue($answers['reply']['made_here']);
        $this->assertSame([true], $answers['updates'], 'one save, marked annotation-only');
    }
}
