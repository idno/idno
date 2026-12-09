<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A content type's address (its `/content/<slug>/` page, the `idno-<slug>` class of its entries) is English whatever the reader's language: only the
 * name that is shown is translated. The site has one event and one note, a catalogue for the private-use locale `qaa` that translates both categories
 * (`Tests\Fixtures\TestCatalogue`), the HomepageTypes plugin, and a home page choice saved as the French slug of Event's category.
 */
final class CategoryAddressTest extends PrivateSiteTestCase
{
    use LogsIn;

    protected const SHARED_SITE = true;

    private const NOTE = 'A note that is not an event';

    private const EVENT = 'An event that is not a note';

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_TRANSLATIONS' => json_encode(['qaa' => ['Events' => 'Qaaevents', 'Status updates' => 'Qaanotes']], JSON_THROW_ON_ERROR)];
    }

    /** The slug of Event's category title in French, read from its catalogue. */
    private function frenchSlug(): string
    {
        $catalogue = (string) file_get_contents(dirname(__DIR__, 2) . '/IdnoPlugins/Event/languages/fr_FR/LC_MESSAGES/event.po');
        $this->assertSame(1, preg_match('/^msgid "Events"\nmsgstr "([^"]+)"/m', $catalogue, $found), 'Event\'s French catalogue translates its category');

        return urlencode(strtolower(str_replace(' ', '', $found[1])));
    }

    protected function seedSharedSite(): void
    {
        $admin = $this->registerUser('ada');
        $page = $this->site()->request('GET', '/account/settings/', ['Cookie' => $admin]);
        $this->site()->request('POST', '/admin/plugins/', ['Cookie' => $admin], (self::formToken($page->body, '/account/settings/')) + ['plugin' => 'HomepageTypes', 'plugin_action' => 'install']);
        $this->runInSite('$slug = ' . $this->literal($this->frenchSlug()) . ';' . <<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $config = \Idno\Core\Idno::site()->config();
        $config->config['default_feed_content'] = [$slug];
        $config->save();
        $note = new \IdnoPlugins\Status\Status();
        $note->body = 'A note that is not an event';
        $event = new \IdnoPlugins\Event\Event();
        foreach (['title' => 'An event that is not a note', 'body' => 'We meet.', 'location' => 'The Library', 'starttime' => '2026-04-10 18:00', 'endtime' => '2026-04-10 20:00', 'timezone' => 'UTC'] as $name => $value) {
            $event->$name = $value;
        }
        foreach ([$note, $event] as $entity) {
            $entity->setOwner($ada);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');
            $entity->save(true);
        }
        return true;
        PHP);
    }

    /**
     * Catches: `/content/<slug>/` listing everything or nothing for a reader whose language translates the category, and entry classes that change
     * with the reader's language.
     */
    public function testAPageInAnotherLanguageKeepsTheCategoryAddresses(): void
    {
        $all = $this->site()->request('GET', '/content/all/', ['Accept-Language' => 'qaa'])->body;
        $this->assertStringContainsString('idno-events', $all);
        $this->assertStringContainsString('idno-statusupdates', $all);
        $this->assertStringNotContainsString('idno-qaaevents', $all);

        $events = $this->site()->request('GET', '/content/events/', ['Accept-Language' => 'qaa'])->body;
        $this->assertStringContainsString(self::EVENT, $events);
        $this->assertStringNotContainsString(self::NOTE, $events);
    }

    /**
     * Catches: an upgraded site's home page choice, saved by an administrator whose page was in French, silently voided for every other reader.
     */
    public function testAHomePageChoiceStoredInAnotherLanguageStillApplies(): void
    {
        $home = $this->site()->request('GET', '/')->body;
        $this->assertStringContainsString(self::EVENT, $home);
        $this->assertStringNotContainsString(self::NOTE, $home);
    }

    /**
     * Catches: a link to `/content/<translated name>/` shared before addresses became English no longer finding its type.
     */
    public function testAnOldTranslatedAddressStillFindsItsType(): void
    {
        $events = $this->site()->request('GET', '/content/qaaevents/', ['Accept-Language' => 'qaa'])->body;
        $this->assertStringContainsString(self::EVENT, $events);
        $this->assertStringNotContainsString(self::NOTE, $events);
    }
}
