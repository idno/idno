<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * An event's time zone is whatever its author's form sent: a value that is no time zone must not stop the event, or the pages that list it, being shown.
 */
final class EventTimezoneTest extends PrivateSiteTestCase
{
    /** Catches: an event saved with a time zone that does not exist (a hand-made request, an older site) answering 500 on its own page and on every page that lists it. */
    public function testAnEventWithAnUnknownTimezoneIsShown(): void
    {
        $this->registerUser('ada');
        $url = $this->runInSite(<<<'PHP'
        $event = new \IdnoPlugins\Event\Event();
        foreach (['title' => 'A meeting somewhere odd', 'body' => 'We meet.', 'location' => 'The Library', 'starttime' => '2026-04-10 18:00', 'endtime' => '2026-04-10 20:00', 'timezone' => 'Not/AZone'] as $name => $value) {
            $event->$name = $value;
        }
        $event->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $event->setAccess('PUBLIC');
        $event->setPublishStatus('published');
        $event->save(true);
        return $event->getURL();
        PHP);

        foreach ([(string) parse_url((string) $url, PHP_URL_PATH), '/content/events/', '/'] as $address) {
            $page = $this->site()->request('GET', $address);
            $this->assertSame(200, $page->status, $address . "\n" . $this->serverLog());
            $this->assertStringContainsString('A meeting somewhere odd', $page->body, $address);
        }
    }

    /** Catches: an event at 18:00 in Los Angeles published to calendars and readers as 18:00 UTC, eight hours early. */
    public function testAnEventsPublishedTimesCarryItsOwnTimeZone(): void
    {
        $this->registerUser('ada');
        $url = $this->runInSite(<<<'PHP'
        $event = new \IdnoPlugins\Event\Event();
        foreach (['title' => 'Garden meetup', 'body' => 'Bring gloves.', 'starttime' => '2027-01-15 18:00', 'endtime' => '2027-01-15 20:00', 'timezone' => 'America/Los_Angeles'] as $name => $value) {
            $event->$name = $value;
        }
        $event->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $event->setAccess('PUBLIC');
        $event->setPublishStatus('published');
        $event->save(true);
        return $event->getURL();
        PHP);

        $page = $this->site()->request('GET', (string) parse_url((string) $url, PHP_URL_PATH));
        $this->assertSame(200, $page->status, $this->serverLog());
        $this->assertMatchesRegularExpression('~class="dt-start"\s+datetime="2027-01-15T18:00:00-08:00"~', $page->body);
        $this->assertMatchesRegularExpression('~class="dt-end"\s+datetime="2027-01-15T20:00:00-08:00"~', $page->body);
    }
}
