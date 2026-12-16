<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

/**
 * What the moderators keep is theirs: no member and no visitor finds a moderation record, by its address, a query, a feed or a search, and the member
 * a report is about never learns who made it.
 */
final class RecordPrivacyTest extends ModerationSiteTestCase
{
    private const NEEDLE = 'unrepeatablesnapshotwords';

    /** @return array{post: string, case: string} */
    private function reportedByZebulon(): array
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('zebulon');
        $post = $this->post('alice', 'A post with ' . self::NEEDLE . ' in it');
        $this->report('zebulon', 'post', $post, 'harassment', 'zebulon says: look at this');

        return ['post' => $post, 'case' => (string) $this->openCase('post', $post)];
    }

    // Catches: a moderation record (case, report, log line) read by a member or a visitor through the entity queries every page and feed is built on.
    public function testNoMemberAndNoVisitorFindsAModerationRecordByQueryOrId(): void
    {
        $this->reportedByZebulon();
        $ids = $this->inPlugin('$ids = []; foreach ([\IdnoPlugins\Moderation\Entities\ModerationCase::class, \IdnoPlugins\Moderation\Entities\Report::class, \IdnoPlugins\Moderation\Entities\LogEntry::class] as $class) { foreach ($class::get([], [], 20) ?: [] as $r) { $ids[] = $r->getID(); } } return $ids;');
        $this->assertGreaterThanOrEqual(3, count($ids), 'the administrator side finds the case, the report and the log line');

        foreach (['alice', 'zebulon', ''] as $who) {
            $found = $this->runInSite(
                '$user = ' . ($who === '' ? 'null' : '\Idno\Entities\User::getByHandle(' . $this->literal($who) . ')') . ';'
                . ' if ($user) { \Idno\Core\Idno::site()->session()->logUserOn($user); } \Idno\Core\Idno::site()->db()->setIgnoreAccess(false);'
                . ' $seen = [];'
                . ' foreach (json_decode(' . $this->literal(json_encode($ids)) . ', true) as $id) { $e = \Idno\Common\Entity::getByID($id); if ($e && $e->canRead()) { $seen[] = $id; } }'
                . ' foreach ([\IdnoPlugins\Moderation\Entities\ModerationCase::class, \IdnoPlugins\Moderation\Entities\Report::class, \IdnoPlugins\Moderation\Entities\LogEntry::class] as $class) { foreach ($class::get([], [], 20) ?: [] as $r) { $seen[] = $r->getID(); } }'
                . ' foreach (\Idno\Common\Entity::getFromAll([], [], 200) ?: [] as $r) { if (in_array($r->getID(), json_decode(' . $this->literal(json_encode($ids)) . ', true), true)) { $seen[] = $r->getID(); } }'
                . ' return $seen;'
            );
            $this->assertSame([], $found, 'what ' . ($who ?: 'a visitor') . ' can read of the moderation records');
        }
    }

    // Catches: the saved copy of a reported post, or a report's words, turning up in a search, a feed or a record's own address for a member or a visitor.
    public function testNoMemberAndNoVisitorFindsAModerationRecordInSearchFeedsOrByAddress(): void
    {
        ['case' => $case] = $this->reportedByZebulon();
        $address = (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->getURL();');
        $path = substr($address, strlen($this->baseUrl()));

        foreach (['alice' => ['Cookie' => $this->cookie('alice')], 'a visitor' => []] as $who => $headers) {
            foreach (['search/?q=zebulon+says', 'content/all/?q=zebulon+says', 'content/all/?_t=rss', 'content/all/?_t=json', 'content/all/?_t=atom', $path, $path . '?_t=json'] as $url) {
                $response = $this->site()->request('GET', $url, $headers);
                $this->assertStringNotContainsString('zebulon says', $response->body, $who . ' reading ' . $url);
                $this->assertStringNotContainsString('Please look', $response->body);
                if ($url === $path || $url === $path . '?_t=json') {
                    $this->assertNotSame(200, $response->status, $who . ' was served a moderation record at its address');
                }
            }
        }
    }

    // Catches: the reported member finding out who reported them, in the pages and JSON about the post, their own profile or their account.
    public function testAReportedMemberCannotLearnTheReporterFromAnyPageOrJson(): void
    {
        ['post' => $post, 'case' => $case] = $this->reportedByZebulon();
        $permalink = substr((string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getDisplayURL();'), strlen($this->baseUrl()));
        $alice = ['Cookie' => $this->cookie('alice')];

        foreach ([$permalink, $permalink . '?_t=json', 'alice', 'alice?_t=json', 'account/settings/', 'content/all/', 'admin/moderation/', 'admin/moderation/case/' . $case, 'moderation/report?type=post&id=' . $post] as $url) {
            $body = $this->site()->request('GET', $url, $alice)->body;
            $this->assertStringNotContainsStringIgnoringCase('zebulon', preg_replace('#<a [^>]*>Zebulon</a>#i', '', $body), 'a page alice reads: ' . $url);
        }

        // Taking the post down tells alice why, and not who reported it
        $this->mail();
        $case = (string) $this->openCase('post', $post);
        $revision = (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->revision;');
        $this->submit('admin1', 'admin/moderation/case/' . $case, 'admin/moderation/case/' . $case . '/action', ['action' => 'remove', 'revision' => $revision]);
        $toAlice = array_values(array_filter($this->mail(), fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'alice@example.com'));
        $this->assertNotEmpty($toAlice, 'alice was told her post was removed');
        foreach ($toAlice as $mail) {
            $this->assertStringNotContainsStringIgnoringCase('zebulon', $mail['subject'] . $mail['text'] . $mail['html'] . $mail['headers']);
            $this->assertStringNotContainsStringIgnoringCase('look at this', $mail['text'] . $mail['html']);
        }
    }
}
