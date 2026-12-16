<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

use Idno\Upgrade\References\ReferenceFields;
use IdnoPlugins\Moderation\Entities\ModerationCase;

/**
 * A moderation case the upgrade converted from a 1.9 site and one the plugin made are the same thing: the plugin finds it, shows it and acts on it.
 */
final class UpgradedCaseTest extends ModerationSiteTestCase
{
    // Catches: the plugin and the upgrade computing a case's key differently, so that a new report of an upgraded case's comment opens a second case.
    public function testTheKeyOfACaseIsTheKeyTheUpgradeMakes(): void
    {
        $this->assertSame(sha1("comment\npost-id\ncomment-id"), ModerationCase::keyFor('comment', 'post-id', 'comment-id'));
        $this->assertSame(sha1("post\npost-id\n"), ModerationCase::keyFor('post', 'post-id'));
        // The upgrade converts the records of these classes: the plugin's entities are those classes
        $this->assertSame(ReferenceFields::CASE, ModerationCase::class);
        $this->assertSame(ReferenceFields::REPORT, \IdnoPlugins\Moderation\Entities\Report::class);
        $this->assertSame(ReferenceFields::LOG_ENTRY, \IdnoPlugins\Moderation\Entities\LogEntry::class);
    }

    // Catches: an upgraded case that cannot be opened, restored from or matched by the plugin because its fields are not the ones the plugin writes.
    public function testThePluginFindsShowsAndRestoresACaseTheUpgradeConverted(): void
    {
        $this->member('admin1', true);
        $this->member('carol');
        $this->member('bob');
        $post = $this->post('admin1', 'A post on a converted site');
        $comment = $this->comment($post, 'carol', 'A comment that was removed before the upgrade');
        $carol = $this->idOf('carol');
        $bob = $this->idOf('bob');
        $admin = $this->idOf('admin1');

        // The case as the upgrade leaves it: record ids throughout, the comment named by its id, the removed comment kept with its author's id
        $case = (string) $this->inPlugin(
            '$post = \Idno\Common\Entity::getByID(' . $this->literal($post) . ');'
            . ' $annotation = $post->getAnnotation(' . $this->literal($comment) . '); $post->removeAnnotation(' . $this->literal($comment) . '); $post->saveAnnotations();'
            . ' $k = new \IdnoPlugins\Moderation\Entities\ModerationCase();'
            . ' $k->target_type = "comment"; $k->target_uuid = ' . $this->literal($post) . '; $k->target_local = ' . $this->literal($comment) . ';'
            . ' $k->target_key = ' . $this->literal(sha1("comment\n" . $post . "\n" . $comment)) . ';'
            . ' $k->subject_uuid = ' . $this->literal($carol) . '; $k->subject_name = "Carol"; $k->subject_url = "";'
            . ' $k->snapshot = ["title" => "", "text" => "A comment that was removed before the upgrade", "url" => "", "author_name" => "Carol", "author_url" => "", "time" => 1, "hash" => "x"];'
            . ' $k->status = "resolved"; $k->outcome = "removed"; $k->reasons = ["spam" => 1]; $k->urgent = false; $k->report_count = 1; $k->first_reported = 1; $k->last_reported = 1;'
            . ' $k->resolved_at = 2; $k->resolved_by = ' . $this->literal($admin) . '; $k->resolved_by_name = "Admin1"; $k->content_removed = true; $k->revision = 3; $k->notes = [["time" => 2, "by" => ' . $this->literal($admin) . ', "by_name" => "Admin1", "text" => "old note"]];'
            . ' $k->reviewed_mailed = [' . $this->literal(sha1($bob)) . ' => "action"];'
            . ' $k->kept_comment = ["subtype" => "reply", "local" => ' . $this->literal($comment) . ', "annotation" => $annotation];'
            . ' $k->save(); $r = new \IdnoPlugins\Moderation\Entities\Report(); $r->case_id = $k->getID(); $r->reporter_uuid = ' . $this->literal($bob) . '; $r->reporter_name = "Bob"; $r->reason = "spam"; $r->description = ""; $r->entries = []; $r->save();'
            . ' return $k->getID();'
        );
        $this->assertSame([], array_filter([$this->openCase('comment', $post, $comment)]), 'it is resolved, so no open case matches');

        $page = $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin1')]);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('old note', $page->body);
        $this->assertStringContainsString('Restore comment', $page->body);

        $restored = $this->submit('admin1', 'admin/moderation/case/' . $case, 'admin/moderation/case/' . $case . '/action', ['action' => 'restore', 'revision' => '3']);
        $this->assertSame(302, $restored->status);
        $this->assertTrue((bool) $this->inPlugin('return (bool) \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getAnnotation(' . $this->literal($comment) . ');'), 'the comment is back under its id');
        $this->assertSame('restored', $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->outcome;'));
    }
}
