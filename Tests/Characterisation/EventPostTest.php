<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * An event's own page: a member who is not its organizer answers it with a button, the answers are drawn as one group for each answer, and
 * "Add to calendar" has a calendar file. Each test starts a site of its own, because it stores answers.
 */
final class EventPostTest extends PermalinkSiteCase
{
    private const EVENT = '00000000000040008000000000000067';

    /**
     * Parses the HTML of a page into something that can be queried with XPath.
     */
    private function parsed(string $body): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $body);

        return new \DOMXPath($document);
    }

    /**
     * An XPath condition that matches elements that have the given CSS class.
     */
    private static function hasClass(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
    }

    /**
     * Reads the answer form of an event as a viewer sees it.
     *
     * @return array{string, array<string, string>} the address the answer form posts to and its hidden fields, as the page of a viewer draws them
     */
    private function answerForm(string $event, string $viewer): array
    {
        $answer = $this->site()->request('GET', $event, $this->asViewer($viewer));
        $this->assertSame(200, $answer->status);
        $page = $this->parsed($answer->body);
        $form = $page->query('//form[' . self::hasClass('idno-event-rsvp') . ']')->item(0);
        if ($form === null) {
            return ['', []];
        }
        $fields = [];
        foreach ($page->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return [(string) parse_url($form->getAttribute('action'), PHP_URL_PATH), $fields];
    }

    /** @return list<array{string, string}> the id and answer of every RSVP post made to the event */
    private function storedAnswers(): array
    {
        return $this->runInSite(<<<'PHP'
        $event = \IdnoPlugins\Event\Event::getByID('00000000000040008000000000000067');
        $found = [];
        foreach (\IdnoPlugins\Event\RSVP::get(['inreplyto' => $event->getURL()], [], 50) as $rsvp) {
            $found[] = [(string) $rsvp->getID(), (string) $rsvp->rsvp];
        }

        return $found;
        PHP);
    }

    /** Catches: an answer button that makes a second RSVP post when the member changes their mind, or buttons offered to the organizer or to a visitor. */
    public function testAMemberAnswersAnEventFromItsPageAndChangingTheAnswerChangesTheSameRsvp(): void
    {
        $paths = $this->seedPermalinkContent();
        $event = '/' . $paths['bob-event'];

        $this->assertSame('', $this->answerForm($event, 'visitor')[0], 'a visitor is offered no answer buttons');
        $this->assertSame('', $this->answerForm($event, 'owner')[0], 'nor is the organizer');

        [$action, $fields] = $this->answerForm($event, 'member');
        $this->assertSame('/rsvp/edit/', $action);
        $posted = $this->site()->request('POST', $action, $this->asViewer('member'), ['rsvp' => 'yes'] + $fields);
        $this->assertSame(302, $posted->status);
        $answers = $this->storedAnswers();
        $this->assertCount(1, $answers);
        $this->assertSame('yes', $answers[0][1]);

        [$action, $fields] = $this->answerForm($event, 'member');
        $this->assertSame('/rsvp/edit/' . $answers[0][0] . '/', $action, 'the buttons now change the RSVP the member made');
        $page = $this->parsed($this->site()->request('GET', $event, $this->asViewer('member'))->body);
        $this->assertSame('yes', $page->query('//form[' . self::hasClass('idno-event-rsvp') . ']//button[@aria-pressed="true"]')->item(0)?->getAttribute('value'), 'and the answer given is the one marked');

        $this->assertSame(302, $this->site()->request('POST', $action, $this->asViewer('member'), ['rsvp' => 'maybe'] + $fields)->status);
        $this->assertSame([[$answers[0][0], 'maybe']], $this->storedAnswers(), 'a changed answer is the same RSVP, not a second one');
    }

    /** Catches: an answer to an event of the same site that waits for the queue (or never arrives on a private or local site), and one that stays listed after its RSVP is deleted. */
    public function testAnAnswerFromThisSiteIsListedOnTheEventAtOnceAndGoesWithItsRsvp(): void
    {
        $paths = $this->seedPermalinkContent();
        $event = '/' . $paths['bob-event'];
        $listed = fn (): array => $this->runInSite(<<<'PHP'
        $event = \IdnoPlugins\Event\Event::getByID('00000000000040008000000000000067');
        $found = [];
        foreach ((array) $event->getAnnotations('rsvp') as $annotation) {
            $found[] = [(string) ($annotation['rsvp'] ?? ''), (string) ($annotation['owner_name'] ?? '')];
        }

        return $found;
        PHP);

        [$action, $fields] = $this->answerForm($event, 'member');
        $this->assertSame(302, $this->site()->request('POST', $action, $this->asViewer('member'), ['rsvp' => 'yes'] + $fields)->status);
        $first = $listed();
        $this->assertCount(1, $first, 'the answer is on the event as soon as it is saved');
        $this->assertSame('yes', $first[0][0]);
        $this->assertNotSame('', $first[0][1], 'with the name of the member who gave it');

        [$action, $fields] = $this->answerForm($event, 'member');
        $this->assertSame(302, $this->site()->request('POST', $action, $this->asViewer('member'), ['rsvp' => 'no'] + $fields)->status);
        $this->assertSame(['no'], array_column($listed(), 0), 'a changed answer replaces the one listed');

        $this->assertTrue($this->runInSite(<<<'PHP'
        $event = \IdnoPlugins\Event\Event::getByID('00000000000040008000000000000067');
        $rsvp = \IdnoPlugins\Event\RSVP::get(['inreplyto' => $event->getURL()], [], 1)[0];
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);

        return (bool) $rsvp->delete();
        PHP));
        $this->assertSame([], $listed(), 'a deleted RSVP is no longer listed');
    }

    /** Catches: a reply to a post of the same site that is filed as a plain mention (or not at all), and one that stays under the post after the reply is deleted. */
    public function testAReplyToAPostOfThisSiteIsListedUnderItAtOnce(): void
    {
        $paths = $this->seedPermalinkContent();
        $target = rtrim($this->baseUrl(), '/') . '/' . $paths['bob-public'];
        $posted = $this->site()->request('POST', '/status/edit/', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => 'I agree with this.', 'inreplyto' => [$target], 'access' => 'PUBLIC']);
        $this->assertSame(302, $posted->status);

        $listed = fn (): array => $this->runInSite('$post = \\Idno\\Common\\Entity::getByID(' . $this->literal((string) $paths['ids']['bob-public']) . '); return ["reply" => array_column(array_values((array) $post->getAnnotations("reply")), "content"), "mention" => count((array) $post->getAnnotations("mention"))];');
        $now = $listed();
        $this->assertCount(1, $now['reply']);
        $this->assertStringContainsString('I agree with this.', $now['reply'][0]);
        $this->assertSame(0, $now['mention'], 'a reply is a reply, not also a mention');

        $this->assertTrue($this->runInSite('\\Idno\\Core\\Idno::site()->db()->setIgnoreAccess(true); $reply = \\IdnoPlugins\\Status\\Status::get(["inreplyto" => ' . $this->literal($target) . '], [], 1)[0]; return (bool) $reply->delete();'));
        $this->assertSame([], $listed()['reply'], 'a deleted reply is no longer listed');
    }

    /** Catches: answers listed one by one with no count, an answer filed under the wrong heading, or one missing from the markup a Microformats parser reads. */
    public function testTheAnswersToAnEventAreOneGroupForEachAnswer(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->assertTrue($this->runInSite(<<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '00000000000040008000000000000067');
        $start = (int) strtotime('2026-02-12 10:00:00 UTC');
        $record['annotations'] = ['rsvp' => []];
        foreach (['Ada' => 'yes', 'Grace' => 'yes', 'Linus' => 'maybe', 'Margaret' => 'no', 'Edsger' => 'YES '] as $name => $answer) {
            $start += 60;
            $record['annotations']['rsvp']['https://remote.example/rsvp/' . md5($name)] = ['permalink' => 'https://remote.example/' . strtolower($name) . '/rsvp', 'owner_name' => $name, 'owner_url' => 'https://remote.example/' . strtolower($name), 'owner_image' => 'https://remote.example/' . strtolower($name) . '.png', 'content' => $name . ' answers', 'rsvp' => $answer, 'time' => $start, 'title' => ''];
        }
        $store->save('entities', $record);

        return true;
        PHP));

        $answer = $this->site()->request('GET', '/' . $paths['bob-event']);
        $this->assertSame(200, $answer->status);
        $page = $this->parsed($answer->body);
        foreach (['yes' => ['Ada', 'Grace', 'Edsger'], 'maybe' => ['Linus'], 'no' => ['Margaret']] as $kind => $people) {
            $groups = $page->query('//details[' . self::hasClass('idno-rsvps-' . $kind) . ']');
            $this->assertSame(1, $groups->length, 'one group of "' . $kind . '"');
            $group = $groups->item(0);
            $this->assertStringContainsString((string) count($people), $page->query('./summary', $group)->item(0)->textContent, 'whose line counts its people');
            $names = [];
            foreach ($page->query('.//li[' . self::hasClass('h-cite') . ']', $group) as $entry) {
                $names[] = trim($page->query('.//a[' . self::hasClass('p-author') . ' and ' . self::hasClass('h-card') . ']', $entry)->item(0)->textContent);
                $this->assertSame($kind, $page->query('.//data[' . self::hasClass('p-rsvp') . ']', $entry)->item(0)?->getAttribute('value'));
            }
            $this->assertSame($people, $names);
        }
    }

    /** Catches: a calendar that shows the event at the wrong hour (the file's times are UTC), or the calendar file of an event the viewer may not read. */
    public function testAnEventHasACalendarFileForThoseWhoMayReadIt(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->assertTrue($this->runInSite(<<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '00000000000040008000000000000067');
        $record['timezone'] = 'America/Los_Angeles';
        $store->save('entities', $record);

        return true;
        PHP));

        $page = $this->site()->request('GET', '/' . $paths['bob-event']);
        $this->assertStringContainsString('/calendar/event/' . self::EVENT . '.ics', $page->body, 'the event links to its calendar file');
        $this->assertStringContainsString('dates=20260511T010000Z%2F20260511T030000Z', $page->body, 'and to a web calendar, with the same times');

        $file = $this->site()->request('GET', '/calendar/event/' . self::EVENT . '.ics');
        $this->assertSame(200, $file->status);
        $this->assertStringStartsWith('text/calendar', (string) ($file->header('Content-Type') ?? ''));
        $this->assertStringContainsString("\r\nDTSTART:20260511T010000Z\r\n", $file->body);
        $this->assertStringContainsString("\r\nDTEND:20260511T030000Z\r\n", $file->body);
        $this->assertStringContainsString("\r\nSUMMARY:Bob's party\r\n", $file->body);

        $this->assertTrue($this->runInSite(<<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '00000000000040008000000000000067');
        $record['access'] = $record['owner'];
        $store->save('entities', $record);

        return true;
        PHP));
        $this->assertSame(404, $this->site()->request('GET', '/calendar/event/' . self::EVENT . '.ics')->status, 'an event only its organizer may read has no calendar file for a visitor');
    }
}
