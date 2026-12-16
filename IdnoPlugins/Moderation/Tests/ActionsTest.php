<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

/**
 * What an administrator does with a case: dismiss, remove, restore, ban, lift the ban, delete, reopen and note, and what the core says happened.
 */
final class ActionsTest extends ModerationSiteTestCase
{
    /** A reported post of Alice's by Bob, and the administrator: returns [post id, case id]. */
    private function reportedPost(string $body = 'A post that gets reported'): array
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', $body);
        $this->report('bob', 'post', $post, 'harassment', 'Please look');

        return [$post, (string) $this->openCase('post', $post)];
    }

    /** The administrator's action on a case, with the form token of the case page and the revision the page showed. @param array<string, string> $fields */
    private function act(string $caseId, string $action, array $fields = [], ?string $revision = null, string $as = 'admin1'): \Tests\Characterisation\SiteResponse
    {
        $revision ??= (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($caseId) . ')->revision;');

        return $this->submit($as, 'admin/moderation/case/' . $caseId, 'admin/moderation/case/' . $caseId . '/action', ['action' => $action, 'revision' => $revision] + $fields);
    }

    private function case(string $caseId): array
    {
        return (array) $this->inPlugin('$k = $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($caseId) . '); return ["status" => $k->status, "outcome" => $k->outcome, "removed" => (bool) $k->content_removed, "notes" => $k->notes, "revision" => $k->revision];');
    }

    private function postStatus(string $postId): string
    {
        return (string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($postId) . ')->getModerationStatus();');
    }

    // Catches: remove not hiding the post, or restore not bringing it back as it was (and back to being published).
    public function testRemovingAPostHidesItAndRestoringPutsItBack(): void
    {
        [$post, $case] = $this->reportedPost();
        $permalink = (string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getDisplayURL();');

        $this->assertSame(302, $this->act($case, 'remove')->status);
        $this->assertSame('removed', $this->postStatus($post));
        $this->assertSame(['status' => 'resolved', 'outcome' => 'removed'], array_intersect_key($this->case($case), ['status' => 1, 'outcome' => 1]));
        $this->assertSame(410, $this->site()->request('GET', substr($permalink, strlen($this->baseUrl())), ['Cookie' => $this->cookie('bob')])->status, 'other members no longer see it');

        $this->assertSame(302, $this->act($case, 'restore')->status);
        $this->assertSame('', $this->postStatus($post));
        $this->assertSame(200, $this->site()->request('GET', substr($permalink, strlen($this->baseUrl())), ['Cookie' => $this->cookie('bob')])->status);
        $this->assertSame('restored', $this->case($case)['outcome']);
    }

    // Catches: a removed comment lost for good, or put back under a new place, so a restore does not undo the removal.
    public function testRemovingACommentKeepsItAndRestoringPutsItBackWhereItWas(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $this->member('carol');
        $post = $this->post('alice', 'A post with a bad comment');
        $comment = $this->comment($post, 'carol', 'The bad comment');
        $this->report('bob', 'comment', $post, 'harassment', '', $comment);
        $case = (string) $this->openCase('comment', $post, $comment);
        $has = fn (): bool => (bool) $this->inPlugin('return (bool) \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getAnnotation(' . $this->literal($comment) . ');');

        $this->act($case, 'remove');
        $this->assertFalse($has(), 'the comment is gone from the post');
        $this->act($case, 'restore');
        $this->assertTrue($has(), 'the comment is back under the id it had');
    }

    // Catches: dismiss changing the content, and a dismissed report that cannot be reopened.
    public function testDismissLeavesThePostAloneAndTheReportCanBeReopened(): void
    {
        [$post, $case] = $this->reportedPost();

        $this->act($case, 'dismiss');
        $this->assertSame('', $this->postStatus($post));
        $this->assertSame('dismissed', $this->case($case)['outcome']);
        $this->assertNull($this->openCase('post', $post));

        $this->act($case, 'reopen');
        $this->assertSame('open', $this->case($case)['status']);
        $this->assertSame($case, $this->openCase('post', $post));
    }

    // Catches: ban not banning (the core's rule), unban not lifting it, and a ban that does not also hide posts when asked.
    public function testBanAndUnbanDoWhatTheCoreSays(): void
    {
        [$post, $case] = $this->reportedPost();
        $alice = $this->idOf('alice');
        $banned = fn (): bool => (bool) $this->inPlugin('return \Idno\Entities\User::getByID(' . $this->literal($alice) . ')->isBanned();');

        $this->act($case, 'ban', ['ban_reason' => 'Harassing members', 'hide_all' => '1', 'remove_content' => '1']);
        $this->assertTrue($banned());
        $this->assertSame('removed', $this->postStatus($post), 'the reported post was taken down with the ban');
        $by = $this->inPlugin('return \Idno\Entities\User::getByID(' . $this->literal($alice) . ')->getBan()["by"];');
        $this->assertSame($this->idOf('admin1'), $by, 'the ban names the administrator by record id');

        $this->act($case, 'unban');
        $this->assertFalse($banned());
    }

    // Catches: an administrator banning themself or the last administrator through the plugin, which would lock the site.
    public function testTheOnlyAdministratorCannotBeBanned(): void
    {
        $this->member('admin1', true);
        $this->member('bob');
        $this->report('bob', 'profile', $this->idOf('admin1'), 'spam');
        $case = (string) $this->openCase('profile', $this->idOf('admin1'));
        $this->act($case, 'ban');
        $this->assertFalse((bool) $this->inPlugin('return \Idno\Entities\User::getByID(' . $this->literal($this->idOf('admin1')) . ')->isBanned();'));
    }

    // Catches: an action done on a case the administrator had not seen as it now is (another moderator got there first).
    public function testAnActionOnAStaleRevisionIsRefusedAndChangesNothing(): void
    {
        [$post, $case] = $this->reportedPost();
        $this->act($case, 'dismiss');
        $this->act($case, 'reopen');

        $this->act($case, 'remove', [], '0');
        $this->assertSame('', $this->postStatus($post));
        $this->assertSame('open', $this->case($case)['status']);
    }

    // Catches: an administrator action done without the form token (a request forged from another site).
    public function testAnActionWithoutTheFormTokenIsRefused(): void
    {
        [$post, $case] = $this->reportedPost();
        $response = $this->site()->request('POST', 'admin/moderation/case/' . $case . '/action', ['Cookie' => $this->cookie('admin1')], ['action' => 'remove', 'revision' => '1']);
        $this->assertGreaterThanOrEqual(300, $response->status);
        $this->assertSame('', $this->postStatus($post));
        $this->assertSame('open', $this->case($case)['status']);
    }

    // Catches: notes lost, or a note changing the revision so that another moderator's open page is refused for nothing.
    public function testANoteIsKeptWithoutChangingTheRevision(): void
    {
        [, $case] = $this->reportedPost();
        $before = $this->case($case)['revision'];
        $this->act($case, 'note', ['note' => 'Spoke to the member']);
        $after = $this->case($case);
        $this->assertSame('Spoke to the member', $after['notes'][0]['text']);
        $this->assertSame($this->idOf('admin1'), $after['notes'][0]['by'], 'the note names its author by record id');
        $this->assertSame($before, $after['revision']);
    }

    // Catches: permanent delete not deleting, and being offered for a case that has not been resolved.
    public function testDeletingPermanentlyNeedsAnEarlierRemovalAndRemovesThePost(): void
    {
        [$post, $case] = $this->reportedPost();
        $this->act($case, 'delete');
        $this->assertSame('open', $this->case($case)['status'], 'nothing is deleted from an open report');

        $this->act($case, 'remove');
        $this->act($case, 'delete');
        $this->assertFalse((bool) $this->inPlugin('return (bool) \Idno\Common\Entity::getByID(' . $this->literal($post) . ');'));
    }

    // Catches: an administrator handling a report about themself when another administrator could.
    public function testAnAdministratorDoesNotSeeAReportAboutThemselfWhenAnotherCould(): void
    {
        $this->member('admin1', true);
        $this->member('admin2', true);
        $this->member('bob');
        $this->report('bob', 'profile', $this->idOf('admin1'), 'spam');
        $case = (string) $this->openCase('profile', $this->idOf('admin1'));

        $this->assertSame(404, $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin1')])->status);
        $this->assertSame(200, $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin2')])->status);
    }
}
