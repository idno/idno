<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A like or a reply is made only on a post the member may read. A post that is private to its owner, or a draft, is answered as a post that is not there (the 410
 * page) when another member names it, and nothing is stored on it; a script's like on a post the member can read answers the two numbers the page's script reads.
 */
final class AnnotationPostAccessTest extends PermalinkSiteCase
{
    private const PRIVATE_NOTE = '00000000000040008000000000000043';

    private const DRAFT = '00000000000040008000000000000044';

    private const PUBLIC_NOTE = '00000000000040008000000000000041';

    /** Leaves out the owned posts the base case would seed: this test's posts are the fixed ones above. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** Posts an annotation of the given type (a like, a reply) on the post with the given id, as the named viewer. */
    private function annotate(string $id, string $viewer, string $type, array $headers = []): SiteResponse
    {
        return $this->site()->request('POST', 'annotation/post/', $this->asViewer($viewer, $headers), ['__bTk' => $this->tokenOf($viewer), 'object' => $id, 'type' => $type, 'body' => 'A reply']);
    }

    /** How many annotations, of every kind together, are stored on the post with the given id. */
    private function annotationCount(string $id): int
    {
        $annotations = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ')[\'annotations\'] ?? [];');

        return is_array($annotations) ? array_sum(array_map('count', $annotations)) : 0;
    }

    // Catches: a member liking or replying on a post they cannot read (another member's private note or draft), which stores an annotation on it and shows the post exists
    public function testAMemberCannotAnnotateAPostThatIsNotTheirsToRead(): void
    {
        $this->seedPermalinkContent();

        foreach ([self::PRIVATE_NOTE, self::DRAFT] as $id) {
            foreach (['like', 'reply'] as $type) {
                $this->assertSame(410, $this->annotate($id, 'member', $type)->status, $id . ' ' . $type);
            }
            $this->assertSame(0, $this->annotationCount($id), $id . ': nothing was stored');
        }
    }
}
