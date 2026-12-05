<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The HomepageTypes plugin (which content types the home page lists) over HTTP on a site of the test's own, with the plugin switched on the way an
 * administrator does it, on the plugins page.
 */
final class HomepageTypesPluginTest extends PrivateSiteTestCase
{
    use LogsIn;

    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->registerUser('ada');
        $this->addUser('bob');
        $this->assertTrue($this->post('/admin/plugins/', ['plugin' => 'HomepageTypes', 'plugin_action' => 'install'])->json()['status'] ?? false, 'the plugin is enabled');
    }

    private function token(string $cookie): string
    {
        $page = $this->site()->request('GET', '/account/settings/', ['Cookie' => $cookie]);

        return self::formToken($page->body, '/account/settings/')['__bTk'] ?? '';
    }

    /** @param array<string, mixed> $fields */
    private function post(string $path, array $fields, ?string $cookie = null, bool $withToken = true): SiteResponse
    {
        $cookie ??= $this->admin;

        return $this->site()->request('POST', $path, ['Cookie' => $cookie], ($withToken ? ['__bTk' => $this->token($cookie)] : []) + $fields);
    }

    /** @return array<int, string> the stored choice (none when it is false) */
    private function storedChoice(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');

        $choice = $document['default_feed_content'] ?? false;

        return is_array($choice) ? $choice : [];
    }

    /**
     * The home page lists only the content types the administrator turned on: a note and an article are published, the choice is notes only, and the
     * article leaves the home page (and a visitor's feed of it) while staying on its own page. Catches: the plugin's setting having no effect on the
     * home page.
     */
    public function testTheChoiceNarrowsTheHomePage(): void
    {
        $this->runInSite(<<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        foreach ([[new \IdnoPlugins\Status\Status(), ['body' => 'A note that stays on the home page']], [new \IdnoPlugins\Text\Entry(), ['title' => 'An article that leaves the home page', 'body' => '<p>x</p>']]] as [$entity, $fields]) {
            foreach ($fields as $name => $value) {
                $entity->$name = $value;
            }
            $entity->setOwner($ada);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');
            $entity->save(true);
        }
        return true;
        PHP);
        $before = $this->site()->request('GET', '/')->body;
        $this->assertStringContainsString('An article that leaves the home page', $before, 'with no choice every type is listed');

        $answer = $this->post('/admin/homepage/', ['default_feed_content' => ['statusupdates']]);
        $this->assertSame(302, $answer->status);

        $home = $this->site()->request('GET', '/')->body;
        $this->assertStringContainsString('A note that stays on the home page', $home);
        $this->assertStringNotContainsString('An article that leaves the home page', $home);
        $all = $this->site()->request('GET', '/content/all/')->body;
        $this->assertStringContainsString('An article that leaves the home page', $all, 'the article is still on the site');
    }

    /**
     * What is stored is the content types the site has, in the order the form sent them, each once; names that are no content type, a class name, a
     * nested list or a field that is not a list are dropped, and nothing left is no choice (every type). The administrator is told once. Catches: a
     * request filling the settings with names that are read at every home page.
     */
    public function testOnlyContentTypesTheSiteHasAreStoredInTheOrderPosted(): void
    {
        $slugs = $this->runInSite('return \Idno\Common\ContentType::getRegisteredCategorySlugs();');
        $this->assertGreaterThanOrEqual(3, count($slugs));

        $this->post('/admin/homepage/', ['default_feed_content' => [$slugs[2], 'no-such-type', $slugs[0], $slugs[2], 'Idno\\Entities\\User', ['nested']]]);
        $this->assertSame([$slugs[2], $slugs[0]], $this->storedChoice());
        $next = $this->site()->request('GET', '/admin/homepage/', ['Cookie' => $this->admin]);
        $this->assertMatchesRegularExpression('#<div id="page-messages">\s*<div#', $next->body, 'the administrator is told');
        $again = $this->site()->request('GET', '/admin/homepage/', ['Cookie' => $this->admin]);
        $this->assertDoesNotMatchRegularExpression('#<div id="page-messages">\s*<div#', $again->body, 'a message is shown once');

        $this->post('/admin/homepage/', ['default_feed_content' => ['no-such-type']]);
        $this->assertSame([], $this->storedChoice(), 'no content type the site has is no choice');
        $this->post('/admin/homepage/', ['default_feed_content' => $slugs[0]]);
        $this->assertSame([], $this->storedChoice(), 'a field that is not a list is no choice');
    }

    /**
     * A save that names no content type, or posts something that is not a list, stores an empty list, which the home page reads as "every type": the
     * setting is always a list; on a site that never chose, nothing is written. Catches: the setting being stored as `false`, a value of another kind
     * than the list the form and the home page read, or a setting row appearing from a save that chose nothing.
     */
    public function testNoChoiceIsStoredAsAnEmptyList(): void
    {
        $this->post('/admin/homepage/', ['default_feed_content' => 'photos']);
        $this->assertArrayNotHasKey('default_feed_content', $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");'), 'a site that never chose stores nothing');
        foreach ([['default_feed_content' => ['statusupdates']], ['default_feed_content' => 'photos'], ['default_feed_content' => ['photos']], ['default_feed_content' => ['no-such-type']]] as $fields) {
            $this->post('/admin/homepage/', $fields);
            $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
            if ($fields['default_feed_content'] === ['statusupdates'] || $fields['default_feed_content'] === ['photos']) {
                $this->assertSame($fields['default_feed_content'], $document['default_feed_content'], 'a choice is stored as the list');
            } else {
                $this->assertSame([], $document['default_feed_content'], 'no choice is stored as an empty list');
            }
        }
    }

    /**
     * Only an administrator's browser session reaches the page and saves: a visitor, a member (with a valid token) and a signed request of the
     * administrator are refused, and so is a save with no form token; nothing changes. Catches: a member or an API client changing what every visitor
     * sees on the home page.
     */
    public function testOnlyAnAdministratorsSessionReachesTheChoiceAndSavesIt(): void
    {
        $bob = $this->loginCookie('bob', 'correct-horse-battery-9');
        $this->post('/admin/homepage/', ['default_feed_content' => ['photos']]);
        $this->assertSame(['photos'], $this->storedChoice());
        $key = $this->apiKeyOf('ada');

        $this->assertSame(403, $this->site()->request('GET', '/admin/homepage/')->status, 'a visitor');
        $this->assertSame(403, $this->site()->request('GET', '/admin/homepage/', ['Cookie' => $bob])->status, 'a member');
        $this->assertSame(403, $this->post('/admin/homepage/', ['default_feed_content' => ['statusupdates']], $bob)->status, 'a member with a token');
        $this->assertSame(403, $this->site()->request('POST', '/admin/homepage/', self::signedHeadersFor('ada', $key, '/admin/homepage/'), ['default_feed_content' => ['statusupdates']])->status, 'a signed request');
        $this->post('/admin/homepage/', ['default_feed_content' => ['statusupdates']], null, false);

        $this->assertSame(['photos'], $this->storedChoice(), 'nothing was stored');
        $this->assertSame(200, $this->site()->request('GET', '/admin/homepage/', ['Cookie' => $this->admin])->status, 'the administrator reaches it');
    }
}
