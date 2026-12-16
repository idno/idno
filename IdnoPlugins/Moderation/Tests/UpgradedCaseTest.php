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

    // Catches: removing and restoring a comment on an upgraded post (a comment stored under its address, as 1.9 did) putting it back under another key, so the
    // site no longer counts it as made here: its author could not delete it and it was drawn as a webmention. The case and the post go through the real conversion.
    public function testAnOpenCaseOfAnUpgradedCommentCanRemoveAndRestoreTheSameComment(): void
    {
        $this->member('admin1', true);
        $this->member('carol');
        $this->member('bob');
        $post = $this->post('admin1', 'A post that was upgraded from 1.9');
        $commentId = md5('a comment of 1.9');
        $setUp = (array) $this->inPlugin(
            '$post = \Idno\Common\Entity::getByID(' . $this->literal($post) . '); $carol = \Idno\Entities\User::getByHandle("carol"); $bob = \Idno\Entities\User::getByHandle("bob");'
            . ' $address = $post->getURL() . "/annotations/' . $commentId . '";'
            . ' $members = \Idno\Upgrade\References\MemberDirectory::of(array_map(fn ($u) => ["id" => $u->getID(), "handle" => $u->getHandle(), "created" => (int) $u->created, "uuid" => $u->publicId()], [$carol, $bob]));'
            . ' $map = \Idno\Upgrade\References\ReferenceMap::of(['
            . '   $post->publicId() => ["id" => $post->getID(), "type" => "entity"], $carol->publicId() => ["id" => $carol->getID(), "type" => "user"], $bob->publicId() => ["id" => $bob->getID(), "type" => "user"],'
            . ' ], $members);'
            . ' $addresses = \Idno\Core\Idno::container()->get(\Idno\Legacy\LegacyIdentityAddresses::class)->current();'
            // the post's comment as 1.9 stored it: under its address, naming its author by profile address, with no mark
            . ' $comment = ["permalink" => $address, "owner_name" => "Carol", "owner_url" => $carol->getURL(), "owner_image" => "", "content" => "A comment of 1.9", "time" => time(), "title" => ""];'
            . ' $stored = \Idno\Upgrade\References\DocumentReferences::convert(["entity_subtype" => "IdnoPlugins\Status\Status", "annotations" => ["reply" => [$address => $comment]]], $map, $addresses)->document;'
            . ' $post->annotations = $stored["annotations"]; $post->saveAnnotations();'
            // the open case as 1.9 stored it, and its report
            . ' $case19 = ["entity_subtype" => \IdnoPlugins\Moderation\Entities\ModerationCase::class, "target_type" => "comment", "target_uuid" => $post->publicId(), "target_local" => $address,'
            . '   "target_key" => sha1("comment\n" . $post->publicId() . "\n" . $address), "subject_uuid" => $carol->publicId(), "subject_name" => "Carol", "subject_url" => "",'
            . '   "snapshot" => ["title" => "", "text" => "A comment of 1.9", "url" => $address, "author_name" => "Carol", "author_url" => $carol->getURL(), "time" => 1, "hash" => "x"],'
            . '   "status" => "open", "outcome" => "", "reasons" => ["spam" => 1], "urgent" => false, "report_count" => 1, "first_reported" => 1, "last_reported" => 1, "revision" => 1, "notes" => [], "reviewed_mailed" => []];'
            . ' $converted = \Idno\Upgrade\References\DocumentReferences::convert($case19, $map, $addresses)->document;'
            . ' $k = new \IdnoPlugins\Moderation\Entities\ModerationCase();'
            . ' foreach ($converted as $field => $value) { if (!in_array($field, ["entity_subtype", "owner", "access"], true)) { $k->$field = $value; } }'
            . ' $k->save();'
            . ' $r = new \IdnoPlugins\Moderation\Entities\Report(); $r->case_id = $k->getID(); $r->reporter_uuid = $bob->getID(); $r->reporter_name = "Bob"; $r->reason = "spam"; $r->description = ""; $r->entries = []; $r->save();'
            . ' return ["case" => $k->getID(), "address" => $address, "comment" => \Idno\Common\Entity::getByID($post->getID())->annotations];'
        );
        $case = (string) $setUp['case'];
        $this->assertSame($case, $this->openCase('comment', $post, $commentId), 'a new report of the comment finds the case the upgrade left');

        $page = $this->site()->request('GET', 'admin/moderation/case/' . $case, ['Cookie' => $this->cookie('admin1')]);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Remove comment', $page->body);
        $revision = (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->revision;');
        $act = fn (string $action, string $revision) => $this->submit('admin1', 'admin/moderation/case/' . $case, 'admin/moderation/case/' . $case . '/action', ['action' => $action, 'revision' => $revision]);
        $postAnnotations = fn () => $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->annotations;');

        $this->assertSame(302, $act('remove', $revision)->status);
        $this->assertFalse((bool) $this->inPlugin('return (bool) \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getAnnotation(' . $this->literal($commentId) . ');'), 'the comment is gone from the post');
        $revision = (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->revision;');
        $this->assertSame(302, $act('restore', $revision)->status);

        $this->assertSame($setUp['comment'], $postAnnotations(), 'the comment is back exactly as it was: the same key and the same content');
        $this->assertNotNull(
            $this->runInSite(
                '$post = \Idno\Common\Entity::getByID(' . $this->literal($post) . '); \Idno\Core\Idno::site()->session()->logUserOn(\Idno\Entities\User::getByHandle("carol"));'
                . ' return $post->authoredAnnotationKey(' . $this->literal((string) $setUp['address']) . ');'
            ),
            'the site still counts the comment as made here, so its author can delete it'
        );
    }
}
