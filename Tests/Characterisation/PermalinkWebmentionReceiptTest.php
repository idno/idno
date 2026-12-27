<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * What a post does with a webmention the endpoint hands it, on a site of the test's own (a webmention writes an annotation): the post's receiver
 * (`PermalinkController::receiveWebmention()`) is given the mention in the site, as the endpoint gives it once it has fetched a source that links to
 * the target. What the endpoint answers over HTTP is `ReceivedWebmentionTest`'s.
 */
final class PermalinkWebmentionReceiptTest extends PermalinkSiteCase
{
    /** Says the site needs none of Bob's posts of each content type and their notes, so it is seeded faster. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * What the page makes of a webmention to a target path from a source: an annotation of the kind the source's markup says.
     *
     * @param string      $targetPath The path of the post that is the target of the mention.
     * @param string      $sourceKind `self` when the source is the target's own page, otherwise a reply from another site.
     * @param string|null $storedId   The id of the record whose annotations are read back afterwards, or null to read none.
     *
     * @return array{result: bool, stored: mixed} Whether the post took the mention, and the annotations stored on the record (times replaced by a marker).
     */
    private function mention(string $targetPath, string $sourceKind, ?string $storedId): array
    {
        $code = <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $target = $site->config()->getURL() . ltrim(%TARGET%, '/');
        $kind = %KIND%;
        $source = $kind === 'self' ? $target : 'https://remote.example/reply-to-the-post';
        $content = '<!DOCTYPE html><html><body class="h-entry"><a class="u-in-reply-to" href="' . $target . '">in reply to</a>'
            . '<span class="p-name e-content">A reply from another site.</span><a class="u-url" href="' . $source . '">permalink</a>'
            . '<a class="p-author h-card" href="https://remote.example/">Remote Author</a></body></html>';
        $response = ['response' => 200, 'content' => $content];
        $parsed = \Idno\Core\Webmention::parseContent($content, $source);
        $result = \Idno\Core\Idno::container()->get(\Idno\Http\Controller\PermalinkController::class)
            ->receiveWebmention('idno_permalink', [basename(rtrim(%TARGET%, '/'))], new \Idno\Http\Webmention\ReceivedWebmention($source, $target, $response, $parsed));
        $stored = null;
        if (%ID% !== null) {
            $record = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', %ID%);
            $stored = $record['annotations'] ?? null;
            if (is_array($stored)) {
                array_walk_recursive($stored, static function (&$value, $key) { if ($key === 'time') { $value = '{time}'; } });
            }
        }

        return ['result' => (bool) $result, 'stored' => $stored];
        PHP;
        $answer = $this->runInSite(str_replace(['%TARGET%', '%KIND%', '%ID%'], [$this->literal($targetPath), $this->literal($sourceKind), $storedId === null ? 'null' : $this->literal($storedId)], $code));
        $this->assertIsArray($answer);

        return $answer;
    }

    /**
     * The replies stored on the post.
     *
     * @param array<string, mixed> $answer What `mention()` returned.
     *
     * @return list<array<string, mixed>> The replies the answer says the post holds.
     */
    private static function replies(array $answer): array
    {
        return array_values((array) ($answer['stored']['reply'] ?? []));
    }

    /** A reply from another site appears under a public post once, however often it is sent, and the post's own page is no reply to itself. */
    public function testAMentionOfAPublicPostIsStoredOnce(): void
    {
        $paths = $this->seedPermalinkContent();
        $ids = $paths['ids'];

        $first = $this->mention($paths['bob-public'], 'reply', $ids['bob-public']);
        $this->assertTrue($first['result']);
        $this->assertCount(1, self::replies($first));
        $this->assertSame('https://remote.example/reply-to-the-post', self::replies($first)[0]['permalink']);
        $this->assertSame('Remote Author', self::replies($first)[0]['owner_name']);

        $again = $this->mention($paths['bob-public'], 'reply', $ids['bob-public']);
        $this->assertTrue($again['result']);
        $this->assertCount(1, self::replies($again), 'the same source is one reply');

        $self = $this->mention($paths['bob-public'], 'self', $ids['bob-public']);
        $this->assertTrue($self['result'], 'a mention from the post itself is taken');
        $this->assertCount(1, self::replies($self), 'and stores nothing');

        $view = $this->mention('view/' . $ids['view-note'], 'reply', $ids['view-note']);
        $this->assertTrue($view['result'], 'a post is mentioned by its view address too');
        $this->assertCount(1, self::replies($view));
    }

    /** A mention must not write on a post its sender could not read, nor tell the sender that such a post exists. */
    public function testAMentionOfAPostAVisitorMayNotReadIsRefusedAndStoresNothing(): void
    {
        $paths = $this->seedPermalinkContent();
        $hidden = [
            'private' => [$paths['bob-owner'], '00000000000040008000000000000043'],
            'members only' => [$paths['bob-site'], '00000000000040008000000000000042'],
            'draft' => [$paths['bob-draft'], '00000000000040008000000000000044'],
            'missing' => ['2026/no-such-slug-here', null],
            'deleted' => [$paths['deleted'], null],
        ];
        foreach ($hidden as $kind => [$path, $id]) {
            $answer = $this->mention($path, 'reply', $id);
            $this->assertFalse($answer['result'], $kind);
            $this->assertNull($answer['stored'], $kind);
        }
    }
}
