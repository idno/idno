<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\NavigationItem;
use PHPUnit\Framework\TestCase;

/**
 * The side navigation marks the page being served, and only that one: a visitor who is on their own profile, a search, the
 * drafts or the settings sees which item they are on; a page that is none of them (someone else's profile, an error page) marks nothing.
 */
final class NavigationItemTest extends TestCase
{
    public function testTheHomeFeedIsHomeAndAFeedAskedToSearchIsSearch(): void
    {
        $this->assertSame('home', NavigationItem::of('Idno\\Pages\\Homepage', 200, '', [], null, false, false));
        $this->assertSame('search', NavigationItem::of('Idno\\Pages\\Homepage', 200, 'garden', [], null, false, false));
    }

    public function testAProfileIsCurrentOnlyForItsOwnerWhateverTheLetterCase(): void
    {
        $this->assertSame('profile', NavigationItem::of('Idno\\Pages\\User\\View', 200, '', ['Ada'], 'ada', false, false));
        $this->assertSame('profile', NavigationItem::of('Idno\\Pages\\User\\Edit', 200, '', ['ada'], 'ada', false, false));
        $this->assertSame('', NavigationItem::of('Idno\\Pages\\User\\View', 200, '', ['bob'], 'ada', false, false));
        $this->assertSame('', NavigationItem::of('Idno\\Pages\\User\\View', 200, '', ['ada'], null, false, false));
    }

    public function testDraftsLoginSettingsAndAdminEachMarkTheirOwnItem(): void
    {
        $this->assertSame('drafts', NavigationItem::of('Idno\\Pages\\Drafts', 200, '', [], 'ada', false, false));
        $this->assertSame('login', NavigationItem::of('Idno\\Pages\\Session\\Login', 200, '', [], null, false, false));
        $this->assertSame('settings', NavigationItem::of('Any\\Plugin\\Page', 200, '', [], 'ada', true, true));
        $this->assertSame('admin', NavigationItem::of('Idno\\Pages\\Admin\\Plugins', 200, '', [], 'ada', false, true));
    }

    public function testAnErrorPageAndAPostsOwnPageMarkNothing(): void
    {
        // The not-found page is drawn by the home page's class, which would count as Home
        $this->assertSame('', NavigationItem::of('Idno\\Pages\\Homepage', 404, '', [], 'ada', false, false));
        $this->assertSame('', NavigationItem::of('Idno\\Pages\\Entity\\View', 200, '', ['id'], 'ada', false, false));
    }
}
