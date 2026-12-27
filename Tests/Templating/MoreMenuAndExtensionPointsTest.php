<?php

declare(strict_types=1);

namespace Tests\Templating;

/**
 * What a plugin adds to the built-in look through the shared extension points is drawn where it belongs, for the right viewer: the "More" menu of
 * every post, comment and profile (`content/menu/items`, `entity/annotations/menu/items`, `entity/User/menu/items`), the side navigation
 * (`shell/nav/items`, `shell/toolbar/personal/items`), the profile's buttons (`entity/User/profile/actions`), the administrator's menu
 * (`admin/menu/items`) and a row of the member search (`forms/components/usersearch/user/actions`). It also holds the menu itself (one menu a post, the
 * owner's edit and delete in it and nobody else's) and the row of kinds of post on a profile.
 *
 * A probe plugin (a Twig and a PHP template for the points, made for the run and removed after it) registers an item for each point the way a bundled plugin does.
 * The site is shared: the tests only read it.
 */
final class MoreMenuAndExtensionPointsTest extends RenderedSiteTestCase
{
    protected const SHARED_SITE = true;

    protected bool $compareGoldens = false;

    private const PROBE = 'ZzMenuProbe';

    /** Removes the probe plugin's files and runs the parent's class tear down. */
    public static function tearDownAfterClass(): void
    {
        self::removeTree(dirname(__DIR__, 2) . '/IdnoPlugins/' . self::PROBE);
        parent::tearDownAfterClass();
    }

    /** Seeds the site and writes the probe plugin, whose templates add an item at each extension point, then enables it. */
    protected function seedSharedSite(): void
    {
        $paths = $this->seedSite();
        $plugin = dirname(__DIR__, 2) . '/IdnoPlugins/' . self::PROBE;
        self::removeTree($plugin);
        mkdir($plugin . '/templates/default/zzmenu', 0777, true);
        file_put_contents($plugin . '/plugin.ini', "[Plugin description]\nname = 'Zz menu probe'\nversion = '1.0'\n");
        file_put_contents($plugin . '/Main.php', <<<'PHP'
        <?php
        namespace IdnoPlugins\ZzMenuProbe {
            class Main extends \Idno\Common\Plugin
            {
                function registerPages()
                {
                    $template = \Idno\Core\Idno::site()->template();
                    $template->extendTemplate('content/menu/items', 'zzmenu/post');
                    $template->extendTemplate('entity/annotations/menu/items', 'zzmenu/comment');
                    $template->extendTemplate('entity/User/menu/items', 'zzmenu/member');
                    $template->extendTemplate('shell/nav/items', 'zzmenu/nav');
                    $template->extendTemplate('shell/toolbar/personal/items', 'zzmenu/personal');
                    $template->extendTemplate('entity/User/profile/actions', 'zzmenu/action');
                    $template->extendTemplate('admin/menu/items', 'zzmenu/admin');
                    $template->extendTemplate('forms/components/usersearch/user/actions', 'zzmenu/row');
                }
            }
        }
        PHP);
        // Twig and PHP templates alike: what a plugin wrote for either engine draws the same
        $templates = [
            'post.html.twig' => '<a class="idno-more-item" href="#zz">ZZ-POST {{ object.getID() }} for {{ current_user() ? current_user().getHandle() : "visitor" }}</a>',
            'comment.tpl.php' => '<a class="idno-more-item" href="#zz">ZZ-COMMENT <?= htmlspecialchars($vars[\'annotation_permalink\']) ?> by <?= htmlspecialchars($vars[\'annotation\'][\'owner_name\']) ?> on <?= htmlspecialchars($vars[\'object\']->getID()) ?></a>',
            'member.html.twig' => '<a class="idno-more-item" href="#zz">ZZ-MEMBER {{ user.getHandle() }}</a>',
            'nav.html.twig' => '<li class="zz-nav">ZZ-NAV current={{ nav_current }}</li>',
            'personal.tpl.php' => '<li class="zz-personal">ZZ-PERSONAL</li>',
            'action.html.twig' => '<a class="idno-btn" href="#zz">ZZ-ACTION {{ user.getHandle() }}</a>',
            'admin.html.twig' => '<a class="idno-admin-nav-item" href="#zz">ZZ-ADMIN</a>',
            'row.tpl.php' => '<span class="zz-row">ZZ-ROW <?= htmlspecialchars($vars[\'user\']->getHandle()) ?></span>',
        ];
        foreach ($templates as $file => $markup) {
            file_put_contents($plugin . '/templates/default/zzmenu/' . $file, $markup);
        }
        $password = $this->literal(self::PASSWORD);
        $this->assertTrue($this->runInSite(<<<PHP
        \$site = \\Idno\\Core\\Idno::site();
        \$site->plugins()->enable('ZzMenuProbe');
        \$at = static fn (string \$when): int => (int) strtotime(\$when . ' UTC');
        \$member = static function (string \$handle, int \$n) use (\$at): \\Idno\\Entities\\User {
            \$user = new \\Idno\\Entities\\User();
            \$user->_id = sprintf('00000000-0000-4000-8000-%012d', \$n);
            \$user->handle = \$handle;
            \$user->email = \$handle . '@example.com';
            \$user->setPassword($password);
            \$user->setTitle(ucfirst(\$handle));
            \$user->uuid = 'https://fixture.example/view/' . \$user->_id;
            \$user->created = \$at('2026-01-03 09:00:00');
            if (!\$user->save(true)) {
                throw new \\RuntimeException('member not saved');
            }

            return \$user;
        };
        \$post = static function (\\Idno\\Common\\Entity \$entity, int \$n, \$owner, array \$fields, string \$access = 'PUBLIC') use (\$at): void {
            \$entity->_id = sprintf('00000000-0000-4000-8000-%012d', \$n);
            foreach (\$fields as \$name => \$value) {
                \$entity->\$name = \$value;
            }
            \$entity->setOwner(\$owner);
            \$entity->setAccess(\$access);
            \$entity->setPublishStatus('published');
            \$entity->created = \$at('2026-03-15 12:00:00');
            \$entity->setSlugResilient((string) (\$fields['title'] ?? \$fields['body']));
            if (!\$entity->save(true)) {
                throw new \\RuntimeException('not saved');
            }
        };
        // Cara has one photo only she can read; Dan has nothing but a reply (stored as its own class by an earlier release)
        \$cara = \$member('cara', 41);
        \$dan = \$member('dan', 42);
        \$post(new \\IdnoPlugins\\Photo\\Photo(), 43, \$cara, ['title' => 'Cara private photo', 'body' => 'Only Cara may see this.'], \$cara->getUUID());
        \$post(new \\IdnoPlugins\\Status\\Reply(), 44, \$dan, ['body' => 'Dan replies elsewhere.', 'inreplyto' => ['https://example.org/post/9']]);
        // A comment Bob made on Ada's note, here: Bob may delete it, and nobody else but Ada
        \$bob = \\Idno\\Entities\\User::getByHandle('bob');
        \$note = \\Idno\\Common\\Entity::getByID('00000000-0000-4000-8000-000000000011');
        \$key = null;
        \$note->addAnnotation('reply', 'Bob Member', \$bob->getDisplayURL(), '', 'Bob comments here.', null, \$at('2026-03-01 17:00:00'), '', ['owner_id' => \$bob->getID()], false, true, true, \$key);

        return \$key !== null;
        PHP));
        unset($paths);
    }

    /** @return array<string, string> the session cookie of each member, by handle (a visitor has none) */
    private function cookies(): array
    {
        static $cookies = [];
        if ($cookies === []) {
            foreach (['ada', 'bob', 'cara'] as $handle) {
                $cookies[$handle] = $this->loginCookie($handle, self::PASSWORD);
            }
        }

        return $cookies;
    }

    /** The body of the page at the path, as the signed-in member of that kind or as a visitor, after checking the answer is 200. */
    private function get(string $path, ?string $as = null): string
    {
        $response = $this->site()->request('GET', $path, $as === null ? [] : ['Cookie' => $this->cookies()[$as]]);
        $this->assertSame(200, $response->status, $path . ' as ' . ($as ?? 'a visitor'));

        return $response->body;
    }

    /**
     * The More menus on the page, in document order.
     *
     * @return list<\DOMElement> The `details` element of each More menu on the page.
     */
    private function menus(string $page): array
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $page);
        libxml_clear_errors();
        $found = [];
        foreach ((new \DOMXPath($document))->query('//details[@data-idno-more-menu]') as $menu) {
            $found[] = $menu;
        }

        return $found;
    }

    /** What a menu offers: the text of each item of its list, with the address of a link. */
    private function items(\DOMElement $menu): array
    {
        $items = [];
        foreach ((new \DOMXPath($menu->ownerDocument))->query('.//*[contains(concat(" ", normalize-space(@class), " "), " idno-more-item ")]', $menu) as $item) {
            $items[] = trim(preg_replace('/\s+/', ' ', $item->textContent));
        }

        return $items;
    }

    /** The menu of one post, comment or profile: the one whose list holds the text. */
    private function menuWith(string $page, string $text): ?\DOMElement
    {
        foreach ($this->menus($page) as $menu) {
            foreach ($this->items($menu) as $item) {
                if (str_contains($item, $text)) {
                    return $menu;
                }
            }
        }

        return null;
    }

    /** The path of the seeded note's page on the site. */
    private function notePath(): string
    {
        return '/' . ltrim((string) $this->runInSite('$e = \Idno\Common\Entity::getByID("00000000-0000-4000-8000-000000000011"); return substr($e->getURL(), strlen(\Idno\Core\Idno::site()->config()->getURL()));'), '/');
    }

    /**
     * Catches: a post's menu that is missing for some viewer, that holds Edit and Delete for someone who may not use them, that is a second menu beside an
     * editor's own, or that drops what a plugin added (a post can be moderated, filed in a portfolio, ... only if its item is drawn).
     */
    public function testAPostHasOneMenuWithTheOwnersEditAndDeleteAndWhatAPluginAdds(): void
    {
        $path = $this->notePath();
        $noteId = '00000000-0000-4000-8000-000000000011';

        foreach (['a visitor' => null, 'another member' => 'bob', 'the owner' => 'ada'] as $who => $as) {
            $page = $this->get($path, $as);
            $menu = $this->menuWith($page, 'ZZ-POST');
            $this->assertNotNull($menu, "the post's menu holds the plugin's item for $who");
            $items = $this->items($menu);
            $this->assertContains('Copy link', $items, "the menu of the post copies its link for $who");
            $this->assertContains('ZZ-POST ' . $noteId . ' for ' . ($as ?? 'visitor'), $items, "the item is drawn with the post and the viewer ($who)");
            $mine = in_array('Edit', $items, true) && in_array('Delete', $items, true);
            $this->assertSame($as === 'ada', $mine, "Edit and Delete are in the menu of the post for the owner only ($who)");
        }
    }

    /** Catches: a menu on the feed's posts that differs from the post page's, so a plugin's action is on one and not the other. */
    public function testEveryPostOfAFeedHasItsOwnMenu(): void
    {
        $page = $this->get('/profile/ada');
        $with = array_filter($this->menus($page), fn (\DOMElement $menu): bool => in_array(true, array_map(fn (string $item): bool => str_starts_with($item, 'ZZ-POST'), $this->items($menu)), true));

        $this->assertGreaterThanOrEqual(5, count($with), 'each post of the stream has the menu with the plugin\'s item');
    }

    /**
     * Catches: a comment's link that does not lead to the comment, a delete offered to someone who may not delete it, and a plugin's item that is not
     * handed the comment it is for.
     */
    public function testACommentsMenuCopiesItsAnchorOffersDeleteToWhoMayAndHoldsWhatAPluginAdds(): void
    {
        $path = $this->notePath();
        $key = $this->commentKey();
        $anchor = 'annotation-' . $key;

        foreach (['a visitor' => [null, false, false], 'bob' => ['bob', false, true], 'ada' => ['ada', true, true]] as $who => [$as, $deletesCarols, $deletesBobs]) {
            $page = $this->get($path, $as);
            $this->assertStringContainsString('id="' . $anchor . '"', $page, 'the comment is the target of its anchor');
            $bobs = $this->menuWith($page, 'by Bob Member');
            $this->assertNotNull($bobs, "Bob's comment has a menu for $who");
            $items = $this->items($bobs);
            $this->assertContains('Copy link', $items);
            $this->assertSame($deletesBobs, in_array('Delete', $items, true), "Delete on Bob's comment for $who");
            $this->assertStringContainsString('#' . $anchor . '"', $page, 'the link copies the address of the comment on its post');
            $carols = $this->menuWith($page, 'by Carol');
            $this->assertNotNull($carols, "Carol's comment has a menu for $who");
            $this->assertSame($deletesCarols, in_array('Delete', $this->items($carols), true), "Delete on Carol's comment for $who");
        }
        $page = $this->get($path);
        $this->assertMatchesRegularExpression('#ZZ-COMMENT \S*' . $key . ' by Bob Member on 00000000-0000-4000-8000-000000000011#', $page, 'the item is handed the comment, its key and the post');
    }

    /** Catches: a profile with no menu, a profile menu that copies the wrong address, and a profile's buttons that a plugin cannot add to. */
    public function testAProfileHasAMenuAndButtonsThatPluginsAddTo(): void
    {
        foreach (['a visitor' => null, 'bob' => 'bob', 'ada' => 'ada'] as $who => $as) {
            $page = $this->get('/profile/ada', $as);
            $menu = $this->menuWith($page, 'ZZ-MEMBER ada');
            $this->assertNotNull($menu, "the profile's menu holds the plugin's item for $who");
            $this->assertContains('Copy link', $this->items($menu));
            $this->assertMatchesRegularExpression('#<a class="idno-more-item" role="menuitem" data-idno-copy-link[^>]*href="[^"]*/profile/ada"#', $page, 'it copies the address of the profile');
            $this->assertMatchesRegularExpression('#<div class="idno-profile-actions">(?:(?!</div>).)*<a class="idno-btn" href="\#zz">ZZ-ACTION ada</a>\s*</div>#s', $page, 'the profile\'s buttons have the plugin\'s');
        }
    }

    /**
     * Catches: the keyboard and the script's absence: the menu is a button that says whether it is open, a list of menu items, and with no script it is a
     * <details> element, which opens by itself.
     */
    public function testTheMenuIsAButtonThatSaysWhetherItIsOpenAndWorksWithoutAScript(): void
    {
        $menu = $this->menus($this->get($this->notePath(), 'ada'))[0];
        $button = (new \DOMXPath($menu->ownerDocument))->query('./summary', $menu)->item(0);
        $this->assertNotNull($button);
        $this->assertSame('button', $button->getAttribute('role'));
        $this->assertSame('false', $button->getAttribute('aria-expanded'));
        $this->assertNotSame('', $button->getAttribute('aria-label'));
        $this->assertSame('details', $menu->tagName, 'without a script it opens by itself');
        $page = $this->get($this->notePath(), 'ada');
        $this->assertMatchesRegularExpression('#<script[^>]+src="[^"]+\.js#', $page, 'the look\'s own script, which adds the keyboard, is loaded');
    }

    /** Catches: the plugin's navigation items appearing for the wrong viewer, or not knowing which page is current. */
    public function testNavigationItemsComeFromPluginsAndPersonalOnesOnlyForTheSignedInMember(): void
    {
        $visitor = $this->get('/');
        $this->assertStringContainsString('<li class="zz-nav">ZZ-NAV current=home</li>', $visitor, 'a plugin\'s item is in the navigation, told which page is current');
        $this->assertStringNotContainsString('ZZ-PERSONAL', $visitor, 'a member\'s own items are for the member');

        $member = $this->get('/profile/bob', 'bob');
        $this->assertStringContainsString('ZZ-NAV current=', $member);
        $this->assertStringContainsString('<li class="zz-personal">ZZ-PERSONAL</li>', $member);
    }

    /** Catches: the administrator's menu and the member search's rows losing what plugins add, or a row offering it for the administrator's own account. */
    public function testTheAdministratorsMenuAndTheMemberSearchRowsCarryPluginItems(): void
    {
        $this->assertStringContainsString('ZZ-ADMIN', $this->get('/admin/', 'ada'));

        $search = $this->site()->request('GET', 'search/users/?query=&template=forms/components/usersearch/user&sort=created&order=desc&limit=100&offset=0', ['Cookie' => $this->cookies()['ada'], 'X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $search->status);
        $rows = (string) $search->json()['rendered'];
        $this->assertStringContainsString('ZZ-ROW bob', $rows, 'another member\'s row has the plugin\'s action');
        $this->assertStringNotContainsString('ZZ-ROW ada', $rows, 'the administrator\'s own row does not offer actions on themselves');
    }

    /**
     * Catches: a profile that lists a kind the viewer cannot read, or none for a kind the member has posted, and a member's replies that are lost
     * because Replies is no kind of its own (they are listed under Status).
     */
    public function testAProfileLinksToTheKindsOfPostTheViewerMaySee(): void
    {
        $kinds = fn (string $page): array => $this->kindLinks($page);

        $ada = $kinds($this->get('/profile/ada'));
        $this->assertSame('All', $ada[0]['label']);
        $this->assertGreaterThanOrEqual(8, count($ada), 'a link for each kind of post Ada has (a note, an article, a photo, a bookmark, an event, a check-in, audio...), "All" first');
        $this->assertSame([true], array_column(array_slice($ada, 0, 1), 'current'), 'the profile itself is the current page');
        $this->assertCount(count($ada), array_unique(array_column($ada, 'url')), 'each kind has an address of its own');
        foreach (array_slice($ada, 1) as $link) {
            $page = $this->get((string) parse_url($link['url'], PHP_URL_PATH));
            $this->assertSame([$link['label']], array_column(array_filter($kinds($page), fn (array $other): bool => $other['current']), 'label'), 'the link leads to a page that marks its kind');
        }

        $bob = $kinds($this->get('/profile/bob'));
        $this->assertSame(['All', 'Status updates'], array_column($bob, 'label'), 'Bob has posted only notes');

        $this->assertSame(['All'], array_column($kinds($this->get('/profile/cara')), 'label'), 'a photo the viewer may not read is no kind to link to');
        $this->assertSame(['All', 'Photos'], array_column($kinds($this->get('/profile/cara', 'cara')), 'label'), 'the member sees their own');

        $dan = $kinds($this->get('/profile/dan'));
        $this->assertSame(['All', 'Status updates'], array_column($dan, 'label'), 'a member with only a reply has status updates, and Replies is not a kind of its own');
        $this->assertStringContainsString('Dan replies elsewhere.', $this->get('/profile/dan'), 'the profile lists the reply');
        $this->assertStringContainsString('Dan replies elsewhere.', $this->get('/profile/dan/' . basename($dan[1]['url'])), 'and so does the page of the kind');

        $photos = $kinds($this->get('/profile/ada/photos'));
        $this->assertSame(['Photos'], array_column(array_filter($photos, fn (array $link): bool => $link['current']), 'label'), 'the kind being shown is marked, and only it');
    }

    /**
     * The links of the profile's row of kinds of post, in order.
     *
     * @return list<array{label: string, url: string, current: bool}> the links of the profile's row of kinds
     */
    private function kindLinks(string $page): array
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $page);
        libxml_clear_errors();
        $links = [];
        foreach ((new \DOMXPath($document))->query('//nav[contains(@class, "idno-content-type-bar")]//a') as $link) {
            $links[] = ['label' => trim($link->textContent), 'url' => $link->getAttribute('href'), 'current' => $link->getAttribute('aria-current') === 'page'];
        }

        return $links;
    }

    /** The key of Bob's reply on the seeded note, as the annotation page names it. */
    private function commentKey(): string
    {
        $key = $this->runInSite('$e = \Idno\Common\Entity::getByID("00000000-0000-4000-8000-000000000011"); foreach ($e->getAnnotations("reply") as $key => $a) { if (($a["owner_name"] ?? "") === "Bob Member") { return \Idno\Common\Entity::annotationIdOf($key); } } return null;');
        $this->assertIsString($key, 'Bob\'s comment is stored');

        return $key;
    }

    /** Deletes the directory with everything in it, if it exists. */
    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir($directory . '/' . $name) ? self::removeTree($directory . '/' . $name) : unlink($directory . '/' . $name);
        }
        rmdir($directory);
    }
}
