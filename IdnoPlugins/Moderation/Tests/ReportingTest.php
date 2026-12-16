<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

/**
 * Members report posts, comments and members; the reports reach the administrators' queue and nobody else.
 */
final class ReportingTest extends ModerationSiteTestCase
{
    // Catches: a report that is accepted but never reaches the queue, or that reports the wrong thing.
    public function testAMemberReportsAPostAndItIsInTheQueueWithItsSavedCopy(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post that is against the rules');

        $response = $this->report('bob', 'post', $post, 'harassment', 'It is aimed at me');
        $this->assertSame(200, $response->status, $response->body);
        $this->assertTrue(json_decode($response->body, true)['ok']);

        $case = $this->openCase('post', $post);
        $this->assertNotNull($case);
        $queue = $this->site()->request('GET', 'admin/moderation/', ['Cookie' => $this->cookie('admin1')]);
        $this->assertSame(200, $queue->status);
        $this->assertStringContainsString('A post that is against the rules', $queue->body);
    }

    // Catches: two members reporting the same post making two cases, or one member's repeated report counting twice.
    public function testReportsOfTheSameThingJoinOneCaseAndAMemberCountsOnce(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $this->member('carol');
        $post = $this->post('alice', 'A post two people dislike');

        $this->report('bob', 'post', $post, 'spam');
        $first = $this->openCase('post', $post);
        $this->report('carol', 'post', $post, 'harassment');
        $this->report('bob', 'post', $post, 'spam', 'again');

        $this->assertSame($first, $this->openCase('post', $post), 'the second reporter joined the same case');
        $count = $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal((string) $first) . ')->report_count;');
        $this->assertSame(2, $count, 'bob reporting twice is one report');
    }

    // Catches: a member reporting themself or their own post, which would fill the queue with noise.
    public function testAMemberCannotReportThemselfOrTheirOwnPost(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $post = $this->post('alice', 'My own post');

        $own = $this->report('alice', 'post', $post, 'spam');
        $this->assertSame(400, $own->status);
        $this->assertNull($this->openCase('post', $post));
        $self = $this->report('alice', 'profile', $this->idOf('alice'), 'spam');
        $this->assertSame(400, $self->status);
    }

    // Catches: a visitor filing reports.
    public function testAVisitorCannotReport(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $post = $this->post('alice', 'A post');

        $visitor = $this->site()->request('POST', 'moderation/report', [], ['type' => 'post', 'id' => $post, 'reason' => 'spam']);
        $this->assertContains($visitor->status, [302, 401, 403]);
        $this->assertNull($this->openCase('post', $post));
    }

    // Catches: a publishing credential (a signed API request, which sends no form token) being able to file reports in the member's name.
    public function testASignedApiRequestCannotReport(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post');

        $signed = $this->site()->request('POST', 'moderation/report', self::signedHeadersFor('bob', $this->apiKeyOf('bob'), '/moderation/report'), ['type' => 'post', 'id' => $post, 'reason' => 'spam']);
        $this->assertNotSame(200, $signed->status);
        $this->assertNull($this->openCase('post', $post));
    }

    // Catches: a report filed without the form token, which a page of another site could make a signed-in member send.
    public function testAReportWithoutTheFormTokenIsRefused(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post');

        $response = $this->site()->request('POST', 'moderation/report', ['Cookie' => $this->cookie('bob')], ['type' => 'post', 'id' => $post, 'reason' => 'spam', 'response' => 'json']);
        $this->assertGreaterThanOrEqual(300, $response->status);
        $this->assertNull($this->openCase('post', $post));
    }

    // Catches: a hostile report description running in the administrator's browser.
    public function testAHostileDescriptionIsDrawnAsText(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post with a hostile report');
        $this->report('bob', 'post', $post, 'spam', '<script>alert(1)</script><img src=x onerror=alert(2)>');

        $case = $this->site()->request('GET', 'admin/moderation/case/' . $this->openCase('post', $post), ['Cookie' => $this->cookie('admin1')]);
        $this->assertSame(200, $case->status);
        $this->assertStringNotContainsString('<script>alert(1)', $case->body);
        $this->assertStringNotContainsString('<img src=x', $case->body);
    }

    // Catches: a flood of reports from one member, the rate limit ten an hour.
    public function testReportsAreLimitedPerHour(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $statuses = [];
        for ($i = 0; $i < 11; $i++) {
            $statuses[] = $this->report('bob', 'post', $this->post('alice', 'Post number ' . $i), 'spam')->status;
        }
        $this->assertSame(429, array_pop($statuses));
        $this->assertSame([200], array_values(array_unique($statuses)));
    }

    // Catches: a report about a comment finding no comment, or naming the wrong one, so the moderators act on the wrong thing.
    public function testAMemberReportsAComment(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $this->member('carol');
        $post = $this->post('alice', 'A post that gets a comment');
        $comment = $this->comment($post, 'carol', 'A rude comment');

        $this->assertSame(200, $this->report('bob', 'comment', $post, 'harassment', '', $comment)->status);
        $case = $this->openCase('comment', $post, $comment);
        $this->assertNotNull($case);
        $subject = $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal((string) $case) . ')->subject_uuid;');
        $this->assertSame($this->idOf('carol'), $subject, 'the case is about the commenter, by record id');
    }

    // Catches: a report on something that is not there turning into an empty case.
    public function testReportingSomethingThatDoesNotExistIsRefused(): void
    {
        $this->member('admin1', true);
        $this->member('bob');
        $response = $this->report('bob', 'post', 'no-such-post', 'spam');
        $this->assertSame(404, $response->status);
    }
}
