<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A post's likes are drawn as one group above its comments: a line that names one or two people, or one person and a count of the rest, which
 * opens the list of everyone. Each test starts a site of its own, because it stores likes and comments on a post.
 */
final class GroupedLikesTest extends PermalinkSiteCase
{
    /**
     * Stores likes from the named people (oldest first) and two comments, the first of them older than every like, on Bob's annotated note.
     *
     * @param list<string> $people the names of the people who liked it, oldest like first
     */
    private function seed(array $people): string
    {
        $paths = $this->seedPermalinkContent();
        $code = <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '0000000000004000800000000000006b');
        $start = (int) strtotime('2026-02-12 10:00:00 UTC');
        $make = static fn (string $name, int $time, string $content): array => ['permalink' => 'https://remote.example/' . strtolower($name) . '/' . $time, 'owner_name' => $name, 'owner_url' => 'https://remote.example/' . strtolower($name), 'owner_image' => 'https://remote.example/' . strtolower($name) . '.png', 'content' => $content, 'time' => $time, 'title' => ''];
        $record['annotations'] = ['reply' => [], 'like' => []];
        $record['annotations']['reply']['https://remote.example/first/' . md5('first')] = $make('Firstwriter', $start - 3600, 'A comment written before anyone liked the post.');
        foreach (%PEOPLE% as $i => $name) {
            $record['annotations']['like']['https://remote.example/like/' . md5($name)] = $make($name, $start + $i * 60, '');
        }
        $record['annotations']['reply']['https://remote.example/last/' . md5('last')] = $make('Lastwriter', $start + 7200, 'A comment written after the likes.');
        $store->save('entities', $record);

        return true;
        PHP;
        $this->assertTrue($this->runInSite(str_replace('%PEOPLE%', 'json_decode(' . $this->literal((string) json_encode($people)) . ', true)', $code)));

        return '/' . $paths['bob-annotated'];
    }

    /** Fetches the page as the viewer and returns it parsed for XPath queries; the page must answer 200. */
    private function parsed(string $address, string $viewer = 'visitor'): \DOMXPath
    {
        $answer = $this->site()->request('GET', $address, $this->asViewer($viewer));
        $this->assertSame(200, $answer->status, $address);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $answer->body);

        return new \DOMXPath($document);
    }

    /** An XPath condition that is true for an element whose class attribute lists the class as a whole word. */
    private static function hasClass(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
    }

    /** Catches: likes scattered among the comments again, a like missing from the markup a Microformats parser reads, or a star count that disagrees with the group. */
    public function testAPostsLikesAreOneGroupAboveItsCommentsAndEveryLikeIsInIt(): void
    {
        $people = ['Ada', 'Grace', 'Linus', 'Margaret'];
        $note = $this->seed($people);

        foreach ([$note, $note . '/annotations/'] as $address) {
            $page = $this->parsed($address);
            $groups = $page->query('//details[' . self::hasClass('idno-likes') . ']');
            $this->assertSame(1, $groups->length, 'one group of likes on ' . $address);
            $group = $groups->item(0);

            $likes = $page->query('.//*[' . self::hasClass('p-like') . ' and ' . self::hasClass('h-cite') . ']', $group);
            $this->assertSame(count($people), $likes->length, 'every like is in the group on ' . $address);
            $authors = [];
            foreach ($likes as $like) {
                $author = $page->query('.//a[' . self::hasClass('p-author') . ' and ' . self::hasClass('h-card') . ']', $like)->item(0);
                $this->assertNotNull($author, 'a like names its author');
                $authors[trim($author->textContent)] = $author->getAttribute('href');
                $this->assertSame(1, $page->query('.//a[' . self::hasClass('u-url') . ']/time[' . self::hasClass('dt-published') . ']', $like)->length, 'and where and when it was made');
            }
            $this->assertSame(array_combine($people, array_map(static fn (string $name): string => 'https://remote.example/' . strtolower($name), $people)), $authors);

            // no comment comes before the group, not even one older than every like
            $this->assertSame(0, $page->query('preceding::*[' . self::hasClass('e-content') . ' and ' . self::hasClass('idno-annotation-text') . ']', $group)->length, 'the likes come first on ' . $address);
            $this->assertSame(2, $page->query('following::*[' . self::hasClass('e-content') . ' and ' . self::hasClass('idno-annotation-text') . ']', $group)->length, 'and both comments follow on ' . $address);
        }

        $page = $this->parsed($note);
        $star = $page->query('(//span[' . self::hasClass('idno-entry-action') . '])[1]/a[last()]')->item(0);
        $this->assertNotNull($star);
        $this->assertSame((string) count($people), trim($star->textContent), 'the count beside the star is the number of likes in the group');
    }

    /** Catches: a long list of likes pushing the comments down the page (it is closed until opened), a short one hiding who liked the post, and likes nobody can remove. */
    public function testAFewLikesNameEveryoneAndManyNameOnePersonAndCountTheRest(): void
    {
        $note = $this->seed(['Ada', 'Grace', 'Linus', 'Margaret']);
        $page = $this->parsed($note, 'owner');
        $group = $page->query('//details[' . self::hasClass('idno-likes') . ']')->item(0);
        $this->assertNotNull($group);
        $this->assertFalse($group->hasAttribute('open'), 'the list is closed until someone opens it');
        $summary = trim($page->query('./summary', $group)->item(0)->textContent);
        $this->assertStringContainsString('Ada', $summary);
        $this->assertStringContainsString('3', $summary, 'the three others are counted');
        foreach (['Grace', 'Linus', 'Margaret'] as $other) {
            $this->assertStringNotContainsString($other, $summary);
        }
        // the post's owner may remove each like: a control for every one, inside the group
        $this->assertSame(4, $page->query('.//*[' . self::hasClass('p-like') . ']//*[' . self::hasClass('idno-annotation-delete') . ']', $group)->length);
        // and a visitor none
        $this->assertSame(0, $this->parsed($note)->query('//details[' . self::hasClass('idno-likes') . ']//*[' . self::hasClass('idno-annotation-delete') . ']')->length);

        $two = $this->seedLikes($note, ['Ada', 'Grace']);
        $summary = trim($this->parsed($two)->query('//details[' . self::hasClass('idno-likes') . ']/summary')->item(0)->textContent);
        $this->assertStringContainsString('Ada', $summary);
        $this->assertStringContainsString('Grace', $summary, 'two people are both named');
    }

    /**
     * Replaces the note's likes with likes from the named people.
     *
     * @param list<string> $people the names of the people who liked it, oldest like first
     */
    private function seedLikes(string $note, array $people): string
    {
        $code = <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '0000000000004000800000000000006b');
        $record['annotations']['like'] = [];
        foreach (%PEOPLE% as $i => $name) {
            $record['annotations']['like']['https://remote.example/like/' . md5($name)] = ['permalink' => 'https://remote.example/' . strtolower($name), 'owner_name' => $name, 'owner_url' => 'https://remote.example/' . strtolower($name), 'owner_image' => '', 'content' => '', 'time' => 1770890400 + $i, 'title' => ''];
        }
        $store->save('entities', $record);

        return true;
        PHP;
        $this->assertTrue($this->runInSite(str_replace('%PEOPLE%', 'json_decode(' . $this->literal((string) json_encode($people)) . ', true)', $code)));

        return $note;
    }
}
