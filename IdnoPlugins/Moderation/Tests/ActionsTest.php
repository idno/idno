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

    /** What the service answers when an administrator acts on a case (for an administrator the pages show no form to). @return array{ok: bool, code: int} */
    private function actAs(string $handle, string $caseId, string $action): array
    {
        return (array) $this->inPlugin(
            '$k = $c(\\IdnoPlugins\\Moderation\\Service\\Records::class)->load(' . $this->literal($caseId) . ');'
            . ' $r = $c(\\IdnoPlugins\\Moderation\\Service\\Decisions::class)->act($k, \\Idno\\Entities\\User::getByHandle(' . $this->literal($handle) . '), ' . $this->literal($action) . ', ["revision" => $k->revision]);'
            . ' return ["ok" => $r["ok"], "code" => $r["code"]];'
        );
    }

    /** The fields of a case as stored now: its status, outcome, whether its content is removed, its notes and its revision. */
    private function case(string $caseId): array
    {
        return (array) $this->inPlugin('$k = $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($caseId) . '); return ["status" => $k->status, "outcome" => $k->outcome, "removed" => (bool) $k->content_removed, "notes" => $k->notes, "revision" => $k->revision];');
    }

    /** The moderation status of a post ("" when it is neither hidden nor removed). */
    private function postStatus(string $postId): string
    {
        return (string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($postId) . ')->getModerationStatus();');
    }

    // Catches: an administrator's action overwriting a decision another administrator made while it ran (the removal, the ban and the mails take time),
    // and losing the note that was added meanwhile.
    public function testADecisionMadeWhileAnActionRunsIsNotOverwritten(): void
    {
        [$post, $case] = $this->reportedPost('A post two administrators decide');
        $result = (array) $this->inPlugin(
            '$id = ' . $this->literal($case) . '; $records = $c(\\IdnoPlugins\\Moderation\\Service\\Records::class);'
            . ' $k = $records->load($id); $admin = \\Idno\\Entities\\User::getByHandle("admin1"); $seen = $k->revision;'
            . ' \\Idno\\Core\\Idno::site()->events()->addListener("moderation/takedown", function () use ($id) {'
            . '   $db = \\Idno\\Core\\Idno::site()->db(); $row = $db->getRecord($id);'
            . '   $row["status"] = "resolved"; $row["outcome"] = "dismissed"; $row["revision"] = (int) $row["revision"] + 1;'
            . '   $row["notes"] = [["time" => time(), "by" => "other", "by_name" => "Other", "text" => "Added by the other administrator"]];'
            . '   $db->saveRecord("entities", $row); });'
            . ' $r = $c(\\IdnoPlugins\\Moderation\\Service\\Decisions::class)->act($k, $admin, "remove", ["revision" => $seen]);'
            . ' \\Idno\\Common\\Entity::clearEntityCache();'
            . ' $after = $records->load($id);'
            . ' return ["ok" => $r["ok"], "outcome" => $after->outcome, "notes" => count((array) $after->notes)];'
        );

        $this->assertFalse($result['ok'], 'the second decision is refused');
        $this->assertSame('dismissed', $result['outcome'], 'the first decision stands');
        $this->assertSame(1, $result['notes'], 'the note added meanwhile is kept');
        $this->assertNotSame('removed', $this->postStatus($post), 'the post the refused action took down is put back');
    }

    // Catches: "hide everything" that stopped part way being impossible to finish (asking again only said "already banned"), or finishing it mailing
    // the member again or lifting the ban.
    public function testAskingAgainToHideEverythingFinishesAnInterruptedBanWithoutAMail(): void
    {
        [$post, $case] = $this->reportedPost('A post an interrupted ban left public');
        $this->act($case, 'ban', ['ban_reason' => 'Harassing members', 'hide_all' => '1', 'notify' => '1']);
        $this->assertSame('hidden', $this->postStatus($post));
        // The hiding stopped before this post
        $this->inPlugin('$p = \\Idno\\Common\\Entity::getByID(' . $this->literal($post) . '); $p->unmoderate(); $p->save(true); return true;');
        $this->assertSame('', $this->postStatus($post));
        $this->mail();

        $result = (array) $this->inPlugin(
            '$b = $c(\\IdnoPlugins\\Moderation\\Service\\Bans::class); $m = \\Idno\\Entities\\User::getByHandle("alice");'
            . ' $r = $b->ban($m, \\Idno\\Entities\\User::getByHandle("admin1"), ["hide_all" => true, "notify" => true]);'
            . ' return ["ok" => $r["ok"], "already" => !empty($r["already"]), "banned" => \\Idno\\Entities\\User::getByHandle("alice")->isBanned()];'
        );

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['already']);
        $this->assertTrue($result['banned'], 'the ban is still in force');
        $this->assertSame('hidden', $this->postStatus($post), 'the post that was left public is hidden now');
        $this->assertSame([], $this->mail(), 'no second mail');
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
        $this->assertFalse($this->actAs('admin1', $case, 'ban')['ok']);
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
        $shown = (array) $this->inPlugin('$k = $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . '); $v = $c(\IdnoPlugins\Moderation\Service\CaseViews::class); return ["list" => $v->item($k)["outcome"], "removal" => $c(\IdnoPlugins\Moderation\Service\Reasons::class)->outcomes()["removed"]];');
        $this->assertNotSame($shown['removal'], $shown['list'], 'the lists no longer say the content was only removed once it was deleted permanently');
        $this->assertSame('removed', $this->case($case)['outcome'], 'the stored outcome is still what restoring reads');
    }

    // Catches: an administrator seeing, counting or acting on a case about themself (as the member reported or as the author of the post reported), on any page or
    // template type, when another administrator is there to handle it; the other administrator must still see it.
    public function testAnAdministratorNeverSeesOrHandlesACaseAboutThemself(): void
    {
        $this->member('admin1', true);
        $this->member('admin2', true);
        $this->member('bob');
        $post = $this->post('admin1', 'A post by the reported administrator');
        $this->report('bob', 'profile', $this->idOf('admin1'), 'spam');
        $this->report('bob', 'post', $post, 'spam');
        $profileCase = (string) $this->openCase('profile', $this->idOf('admin1'));
        $postCase = (string) $this->openCase('post', $post);

        foreach ([$profileCase, $postCase] as $case) {
            foreach (['', '?_t=json', '?_t=jsonp&callback=x'] as $suffix) {
                $this->assertSame(404, $this->site()->request('GET', 'admin/moderation/case/' . $case . $suffix, ['Cookie' => $this->cookie('admin1')])->status, 'the case page' . $suffix);
            }
            $this->assertSame(404, $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin1'), 'X-Requested-With' => 'XMLHttpRequest'])->status);
            $this->assertSame(200, $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin2')])->status, 'another administrator sees it');
        }
        $this->assertSame(404, $this->site()->request('GET', 'admin/moderation/member/' . $this->idOf('admin1'), ['Cookie' => $this->cookie('admin1')])->status, 'their own record');

        $this->assertSame(403, $this->actAs('admin1', $postCase, 'remove')['code']);
        $this->assertSame('', $this->postStatus($post), 'the reported administrator could not take their own post down either');
        $this->assertSame('open', $this->case($postCase)['status']);

        foreach (['admin/moderation/', 'admin/moderation/?tab=resolved', 'admin/moderation/?tab=log', 'admin/moderation/?_t=json'] as $path) {
            $body = $this->site()->request('GET', $path, ['Cookie' => $this->cookie('admin1')])->body;
            $this->assertStringNotContainsString('A post by the reported administrator', $body, $path);
            $this->assertStringNotContainsString($profileCase, $body, $path);
        }
        $count = fn (string $handle): int => (int) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->countOpen(\Idno\Entities\User::getByHandle(' . $this->literal($handle) . '));');
        $this->assertSame(0, $count('admin1'), 'not counted for them');
        $this->assertSame(2, $count('admin2'));
        $this->assertStringContainsString('A post by the reported administrator', $this->site()->request('GET', 'admin/moderation/', ['Cookie' => $this->cookie('admin2')])->body);
    }

    // Catches: the only administrator being shown who reported them (the report form promises the person reported is never told), or being mailed about it:
    // such a case stays unhandled until another administrator is there.
    public function testTheOnlyAdministratorDoesNotSeeACaseAboutThemselfAndIsNotMailedAboutIt(): void
    {
        $this->member('admin1', true);
        $this->member('bob');
        $this->mail();
        $this->report('bob', 'profile', $this->idOf('admin1'), 'harassment', 'Words of the reporter');
        $case = (string) $this->openCase('profile', $this->idOf('admin1'));
        $this->assertNotSame('', $case);

        $this->assertSame(404, $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin1')])->status);
        $queue = $this->site()->request('GET', 'admin/moderation/', ['Cookie' => $this->cookie('admin1')]);
        $this->assertStringNotContainsString('Words of the reporter', $queue->body);
        $this->assertSame(0, (int) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->countOpen(\Idno\Entities\User::getByHandle("admin1"));'));
        $this->assertSame(403, $this->actAs('admin1', $case, 'ban')['code']);
        $this->assertSame('open', $this->case($case)['status'], 'nothing was done to it');
        $this->assertFalse((bool) $this->inPlugin('return \Idno\Entities\User::getByHandle("admin1")->isBanned();'));
        $toAdmin = array_filter($this->mail(), fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'admin1@example.com');
        $this->assertSame([], array_values($toAdmin), 'the reported administrator is not mailed the report');
    }

    // Catches: the member record page not banning or lifting a ban (it works without any report), and an administrator banning themself from their own record.
    public function testTheMemberRecordPageBansAndLiftsWithoutAReportButNotForTheAdministratorThemself(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $alice = $this->idOf('alice');
        $page = 'admin/moderation/member/' . $alice;
        $banned = fn (string $handle): bool => (bool) $this->inPlugin('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->isBanned();');

        $this->assertSame(302, $this->submit('admin1', $page, $page, ['action' => 'ban', 'ban_reason' => 'Spamming'])->status);
        $this->assertTrue($banned('alice'));
        $this->assertSame(302, $this->submit('admin1', $page, $page, ['action' => 'unban'])->status);
        $this->assertFalse($banned('alice'));

        $own = 'admin/moderation/member/' . $this->idOf('admin1');
        $this->assertSame(404, $this->site()->request('GET', $own, ['Cookie' => $this->cookie('admin1')])->status, 'an administrator has no record page of their own');
        $token = self::formToken($this->site()->request('GET', $page, ['Cookie' => $this->cookie('admin1')])->body, $page);
        $this->site()->request('POST', $own, ['Cookie' => $this->cookie('admin1')], $token + ['action' => 'ban']);
        $this->assertFalse($banned('admin1'), 'nobody bans themself from their own record');
    }

    // Catches: the queue putting an urgent report (child safety, violence, self-harm) behind older ordinary ones.
    public function testUrgentCasesComeFirstThenTheOldest(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $first = $this->post('alice', 'First ordinary post');
        $second = $this->post('alice', 'Second urgent post');
        $this->report('bob', 'post', $first, 'spam');
        $this->report('bob', 'post', $second, 'violence');

        $body = $this->site()->request('GET', 'admin/moderation/', ['Cookie' => $this->cookie('admin1')])->body;
        $this->assertGreaterThan(0, strpos($body, 'Second urgent post'));
        $this->assertLessThan(strpos($body, 'First ordinary post'), strpos($body, 'Second urgent post'), 'the urgent one is listed first');
    }

    // Catches: a new report of something already dealt with being added to the old, closed case, so that no administrator is ever shown it.
    public function testANewReportAfterTheCaseWasResolvedOpensANewCase(): void
    {
        [$post, $case] = $this->reportedPost();
        $this->member('carol');
        $this->act($case, 'dismiss');
        $this->assertNull($this->openCase('post', $post));

        $this->assertSame(200, $this->report('carol', 'post', $post, 'harassment')->status);
        $new = $this->openCase('post', $post);
        $this->assertNotNull($new);
        $this->assertNotSame($case, $new);
    }
}
