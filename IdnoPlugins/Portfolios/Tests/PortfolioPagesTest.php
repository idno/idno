<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Tests;

/**
 * What members and visitors do with portfolios over HTTP.
 */
final class PortfolioPagesTest extends PortfoliosSiteTestCase
{
    // Catches: a member who cannot make, publish, unpublish and delete a portfolio, a draft that anyone can read, or a delete that takes the posts with it.
    public function testAMemberMakesPublishesAndDeletesAPortfolioAndItsPostsStay(): void
    {
        $this->member('alice');
        $post = $this->post('alice', 'A post worth showing');

        $made = $this->submit('alice', 'portfolio/edit', ['name' => 'Best Work', 'description' => 'The pieces I am proudest of']);
        $this->assertSame(302, $made->status, $made->body);
        $this->assertStringEndsWith('/profile/alice/portfolio/best-work', (string) $made->header('Location'));
        $id = (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \IdnoPlugins\Portfolios\Portfolio::getOne(["portfolio_slug" => "best-work"])->getID();');
        $this->assertSame(404, $this->get('profile/alice/portfolio/best-work')->status, 'a new portfolio is a draft: a visitor does not find it');
        $this->assertSame(200, $this->get('profile/alice/portfolio/best-work', 'alice')->status);

        $this->assertSame(302, $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'add', 'object' => $post])->status);
        $this->assertSame(302, $this->submit('alice', 'portfolio/edit/' . $id, ['publish_status' => 'published'])->status);
        $page = $this->get('profile/alice/portfolio/best-work');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('h-feed', $page->body);
        $this->assertStringContainsString('h-entry', $page->body, 'the posts in it are drawn as entries');
        $this->assertStringContainsString('A post worth showing', $page->body);
        $this->assertStringContainsString('The pieces I am proudest of', $page->body);
        $this->assertStringContainsString('p-author h-card', $page->body);
        $this->assertSame(200, $this->get('profile/alice/portfolios')->status);

        $this->assertSame(302, $this->submit('alice', 'portfolio/edit/' . $id, ['publish_status' => 'draft'])->status);
        $this->assertSame(404, $this->get('profile/alice/portfolio/best-work')->status, 'unpublished again');

        $this->assertSame(302, $this->submit('alice', 'portfolio/delete/' . $id, [])->status);
        $this->assertSame(404, $this->get('profile/alice/portfolio/best-work', 'alice')->status);
        $this->assertSame('A post worth showing', $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->body;'), 'deleting a portfolio deletes no post');
    }

    // Catches: someone other than the owner (another member, an administrator) changing or deleting a portfolio, or a member filing another member's post in theirs.
    public function testOnlyTheOwnerChangesAPortfolioAndOnlyWithTheirOwnPosts(): void
    {
        $this->member('alice');
        $this->member('bob');
        $this->member('admin1', true);
        $mine = $this->post('alice', 'Alice wrote this');
        $theirs = $this->post('bob', 'Bob wrote this');
        $id = $this->portfolio('alice', 'Alices work', [$mine]);

        foreach (['bob', 'admin1'] as $other) {
            $this->assertSame(403, $this->submit($other, 'portfolio/items/' . $id, ['action' => 'remove', 'object' => $mine])->status, $other . ' cannot change the list');
            $this->assertSame(403, $this->submit($other, 'portfolio/edit/' . $id, ['name' => 'Taken over'])->status, $other . ' cannot rename it');
        }
        $this->assertSame(403, $this->submit('bob', 'portfolio/delete/' . $id, [])->status, 'another member cannot delete it');
        $this->assertSame([$mine], $this->items($id));
        $this->assertSame('Alices work', $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal($id) . ')->getTitle();'));

        $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'add', 'object' => $theirs]);
        $this->assertSame([$mine], $this->items($id));

        $picker = $this->get('portfolio/pick?object=' . $mine, 'bob');
        $this->assertSame(403, $picker->status, 'Bob cannot file Alice\'s post');
        $this->assertSame([$mine], $this->items($id));
    }

    // Catches: a post the viewer may not read (private, a draft, taken down by a moderator) being drawn or counted in a published portfolio.
    public function testAViewerSeesOnlyThePostsTheyMayReadAndTheyAreCounted(): void
    {
        $this->member('alice');
        $this->member('bob');
        $public = $this->post('alice', 'Public piece');
        $site = $this->post('alice', 'Members only piece', 'SITE');
        $private = $this->post('alice', 'Private piece', 'PRIVATE');
        $draft = $this->post('alice', 'Draft piece', 'PUBLIC', 'draft');
        $removed = $this->post('alice', 'Removed piece', 'PUBLIC', 'removed');
        $this->portfolio('alice', 'Mixed', [$public, $site, $private, $draft, $removed]);

        $visitor = $this->get('profile/alice/portfolio/mixed');
        $this->assertStringContainsString('Public piece', $visitor->body);
        foreach (['Members only piece', 'Private piece', 'Draft piece', 'Removed piece'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $visitor->body, 'a visitor is not shown: ' . $hidden);
        }
        $this->assertStringContainsString('data-portfolio-count="1"', $visitor->body);

        $member = $this->get('profile/alice/portfolio/mixed', 'bob');
        $this->assertStringContainsString('Members only piece', $member->body);
        $this->assertStringNotContainsString('Private piece', $member->body);
        $this->assertStringContainsString('data-portfolio-count="2"', $member->body);

        $owner = $this->get('profile/alice/portfolio/mixed', 'alice');
        foreach (['Public piece', 'Members only piece', 'Private piece', 'Draft piece'] as $shown) {
            $this->assertStringContainsString($shown, $owner->body, 'the owner sees: ' . $shown);
        }
        $this->assertStringNotContainsString('Removed piece', $owner->body, 'a post taken down is shown to no one in a portfolio');
        $this->assertStringContainsString('data-portfolio-count="4"', $owner->body);
    }

    // Catches: a deleted post still listed in the portfolios (a dead entry that counts), and a post left in a portfolio of a member who no longer owns it.
    public function testADeletedPostLeavesEveryPortfolio(): void
    {
        $this->member('alice');
        $keep = $this->post('alice', 'Stays');
        $gone = $this->post('alice', 'Goes');
        $first = $this->portfolio('alice', 'First', [$keep, $gone]);
        $second = $this->portfolio('alice', 'Second', [$gone], true);

        $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($gone) . ')->delete();');

        $this->assertSame([$keep], $this->items($first));
        $this->assertSame([], $this->items($second));
    }

    // Catches: a banned member's portfolios still being served under a profile that is gone, and not coming back when the ban is lifted.
    public function testABannedMembersPortfoliosAreNotFoundUnlessTheProfileIsShown(): void
    {
        $admin = $this->member('admin1', true);
        $this->member('alice');
        $this->portfolio('alice', 'Visible work', [$this->post('alice', 'A piece')]);
        $this->assertSame(200, $this->get('profile/alice/portfolio/visible-work')->status);

        $this->runInSite('$u = \Idno\Entities\User::getByHandle("alice"); return $u->ban("spam", ' . $this->literal($admin) . ', true) && $u->save(true);');
        $this->assertSame(404, $this->get('profile/alice/portfolios')->status);
        $this->assertSame(404, $this->get('profile/alice/portfolio/visible-work')->status);
        $this->assertSame(200, $this->get('profile/alice/portfolio/visible-work', 'admin1')->status, 'an administrator can look');

        $this->runInSite('$u = \Idno\Entities\User::getByHandle("alice"); $u->unban(); return $u->save(true);');
        $this->assertSame(200, $this->get('profile/alice/portfolio/visible-work')->status);
    }

    // Catches: a banned member's portfolio still read by anyone at its record address and in its JSON form (the profile address was hidden, this one was not), and gone for good after the ban is lifted.
    public function testABannedMembersPortfolioIsNotFoundAtItsRecordAddressEither(): void
    {
        $admin = $this->member('admin1', true);
        $this->member('alice');
        $id = $this->portfolio('alice', 'Record address work', [$this->post('alice', 'A piece')]);
        $this->assertSame(200, $this->get('view/' . $id)->status, 'control: it is read before the ban');

        $this->runInSite('$u = \Idno\Entities\User::getByHandle("alice"); return $u->ban("spam", ' . $this->literal($admin) . ', true) && $u->save(true);');
        foreach (['view/' . $id, 'view/' . $id . '?_t=json'] as $address) {
            $this->assertSame(410, $this->get($address)->status, $address . ' answers as a post that is not there');
        }
        $this->assertSame(200, $this->get('view/' . $id, 'admin1')->status, 'an administrator can look');

        $this->runInSite('$u = \Idno\Entities\User::getByHandle("alice"); $u->unban(); return $u->save(true);');
        $this->assertSame(200, $this->get('view/' . $id)->status);
    }

    // Catches: a portfolio page whose head announces an ActivityPub version of it that nothing serves (the address instead led to the record page).
    public function testAPortfolioPageDoesNotAnnounceAnActivityPubVersion(): void
    {
        $this->member('alice');
        $this->portfolio('alice', 'No federation', [$this->post('alice', 'A piece')]);

        $page = $this->get('profile/alice/portfolio/no-federation');

        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('application/activity+json', $page->body);
    }

    // Catches: a form that changes a portfolio without the session's form token (a page that makes a member's browser post for them).
    public function testNothingChangesWithoutAFormToken(): void
    {
        $this->member('alice');
        $id = $this->portfolio('alice', 'Original', []);
        $cookie = ['Cookie' => $this->cookie('alice')];

        $this->assertGreaterThanOrEqual(300, $this->site()->request('POST', 'portfolio/edit', $cookie, ['name' => 'Sneaky'])->status);
        $this->assertGreaterThanOrEqual(300, $this->site()->request('POST', 'portfolio/edit/' . $id, $cookie, ['name' => 'Changed'])->status);
        $this->assertGreaterThanOrEqual(300, $this->site()->request('POST', 'portfolio/delete/' . $id, $cookie, [])->status);

        $this->assertSame(['Original'], (array) $this->runInSite('return array_map(fn ($p) => $p->getTitle(), \IdnoPlugins\Portfolios\Portfolio::get([]));'));
    }

    // Catches: markup in a portfolio's name or description running in a visitor's page.
    public function testAHostileNameAndDescriptionArePrintedAsText(): void
    {
        $this->member('alice');
        $made = $this->submit('alice', 'portfolio/edit', ['name' => '<script>alert(1)</script> Mine', 'description' => '<img src=x onerror=alert(2)>', 'publish_status' => 'published']);
        $this->assertSame(302, $made->status);
        $page = $this->get((string) preg_replace('#^https?://[^/]+/#', '', (string) $made->header('Location')));

        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('<script>alert(1)', $page->body);
        $this->assertStringNotContainsString('<img src=x', $page->body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Mine', $page->body);
    }

    // Catches: the menu of a post offering "Add to portfolio" on someone else's post, a profile without its Portfolios button, or no way to reach one's own list.
    public function testTheMenuTheProfileAndTheNavigationOfferPortfolios(): void
    {
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post with a menu');
        $permalink = (string) preg_replace('#^https?://[^/]+/#', '', (string) $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getDisplayURL();'));

        $this->assertStringContainsString('data-portfolio-pick', $this->get($permalink, 'alice')->body, 'on her own post');
        $this->assertStringNotContainsString('data-portfolio-pick', $this->get($permalink, 'bob')->body, 'not on anyone else\'s');
        $this->assertStringNotContainsString('data-portfolio-pick', $this->get($permalink)->body, 'not for a visitor');

        $own = $this->get('profile/alice', 'alice');
        $this->assertStringContainsString('data-portfolios-button', $own->body, 'a member always has the button on their own profile');
        $this->assertStringContainsString('/profile/alice/portfolios', $own->body, 'and the navigation links to the list');
        $this->assertStringNotContainsString('data-portfolios-button', $this->get('profile/alice', 'bob')->body, 'others see it only when there is something to see');
        $this->assertStringNotContainsString('/profile/alice/portfolios', $this->get('profile/alice')->body, 'nor is there a link for a visitor');

        $this->portfolio('alice', 'Shown', [$post]);
        $this->assertStringContainsString('data-portfolios-button', $this->get('profile/alice', 'bob')->body);
        $this->assertStringContainsString('aria-current="page"', $this->get('profile/alice/portfolios', 'alice')->body, 'the navigation marks the page as the member\'s own');
    }

    // Catches: the picker not filing a post into the chosen portfolios, not taking it out of the ones unticked, or filing it into someone else's.
    public function testThePickerFilesAPostIntoSeveralPortfoliosAndTakesItOut(): void
    {
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'Picked');
        $one = $this->portfolio('alice', 'One');
        $two = $this->portfolio('alice', 'Two', [$post]);
        $others = $this->portfolio('bob', 'Bobs');

        $form = $this->get('portfolio/pick?object=' . $post, 'alice');
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('data-portfolio-picker', $form->body);

        $saved = $this->submit('alice', 'portfolio/pick', ['object' => $post, 'portfolios' => [$one, $others], 'new_name' => 'Fresh']);
        $this->assertSame(302, $saved->status);
        $this->assertSame([$post], $this->items($one));
        $this->assertSame([], $this->items($two), 'unticked: taken out');
        $this->assertSame([], $this->items($others), 'Bob\'s portfolio is not Alice\'s to change');
        $fresh = (array) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $p = \IdnoPlugins\Portfolios\Portfolio::getOne(["portfolio_slug" => "fresh"]); return [$p->getPublishStatus(), $p->getItemIds()];');
        $this->assertSame(['draft', [$post]], $fresh, 'a portfolio named in the picker starts as a draft with the post in it');
    }

    // Catches: the owner's buttons not moving a post up or down or taking it out, or moving the wrong one.
    public function testPostsAreMovedAndRemovedOnThePortfolioPage(): void
    {
        $this->member('alice');
        $a = $this->post('alice', 'Post A');
        $b = $this->post('alice', 'Post B');
        $c = $this->post('alice', 'Post C');
        $id = $this->portfolio('alice', 'Ordered', [$a, $b, $c]);

        $page = $this->get('profile/alice/portfolio/ordered', 'alice');
        $this->assertSame(200, $page->status);
        $this->assertSame(strpos($page->body, 'Post A') < strpos($page->body, 'Post C'), true, 'in the owner\'s order');
        $this->assertStringContainsString('portfolio/items/' . $id, $page->body, 'the owner has the controls');
        $this->assertStringNotContainsString('portfolio/items/', $this->get('profile/alice/portfolio/ordered')->body, 'a visitor has none');

        $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'down', 'object' => $a]);
        $this->assertSame([$b, $a, $c], $this->items($id));
        $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'up', 'object' => $c]);
        $this->assertSame([$b, $c, $a], $this->items($id));
        $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'remove', 'object' => $c]);
        $this->assertSame([$b, $a], $this->items($id));
    }

    // Catches: a portfolio with an abusive name that nobody but its owner can remove, or an administrator who can also rewrite or reorder a member's portfolio.
    public function testAnAdministratorDeletesAnyPortfolioButChangesNone(): void
    {
        $this->member('alice');
        $this->member('bob');
        $this->member('admin1', true);
        $post = $this->post('alice', 'Stays after the portfolio goes');
        $id = $this->portfolio('alice', 'Against the rules', [$post]);

        $page = $this->get('profile/alice/portfolio/against-the-rules', 'admin1')->body;
        $this->assertStringContainsString('portfolio/delete/' . $id, $page, 'an administrator is offered the delete');
        $this->assertStringNotContainsString('portfolio/edit/' . $id, $page, 'and nothing to edit');
        $this->assertStringNotContainsString('portfolio/delete/' . $id, $this->get('profile/alice/portfolio/against-the-rules', 'bob')->body, 'another member is not');

        $this->assertSame(403, $this->submit('admin1', 'portfolio/edit/' . $id, ['name' => 'Renamed by an administrator'])->status);
        $this->assertSame(403, $this->submit('bob', 'portfolio/delete/' . $id, [])->status);
        $this->assertSame([$post], $this->items($id));

        $deleted = $this->submit('admin1', 'portfolio/delete/' . $id, []);
        $this->assertSame(302, $deleted->status);
        $this->assertStringEndsWith('/profile/alice/portfolios', (string) $deleted->header('Location'), 'back to the list of the member it belonged to');
        $this->assertSame(404, $this->get('profile/alice/portfolio/against-the-rules', 'alice')->status);
        $this->assertSame('Stays after the portfolio goes', $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->body;'));
    }

    // Catches: a member making portfolios without end (the list and the picker then grow without end), by the form or by naming one in the picker.
    public function testAMemberHasAtMostFiftyPortfolios(): void
    {
        $this->member('alice');
        $post = $this->post('alice', 'A post to file');
        $make = '\\Idno\\Core\\Idno::site()->db()->setIgnoreAccess(true); $u = \\Idno\\Entities\\User::getByHandle("alice");'
            . ' for ($i = 1; $i <= 50; $i++) { $p = new \\IdnoPlugins\\Portfolios\\Portfolio(); $p->setOwner($u); $p->setName("Work " . $i); $p->save(true); }';
        $this->runInSite($make);
        $count = fn (): int => (int) $this->runInSite('\\Idno\\Core\\Idno::site()->db()->setIgnoreAccess(true); return \\IdnoPlugins\\Portfolios\\Portfolio::count([]);');
        $this->assertSame(50, $count());

        $picker = 'portfolio/pick?object=' . $post;
        $this->assertSame(302, $this->submit('alice', 'portfolio/edit', ['name' => 'One too many'], $picker, 'portfolio/pick')->status);
        $this->assertSame(50, $count(), 'the form does not make a 51st');
        $this->assertStringContainsString('at most', $this->get('profile/alice/portfolios', 'alice')->body, 'and says why');

        $this->submit('alice', 'portfolio/pick', ['object' => $post, 'new_name' => 'Another too many'], $picker, 'portfolio/pick');
        $this->assertSame(50, $count(), 'nor does the picker');

        $this->member('bob');
        $this->assertSame(302, $this->submit('bob', 'portfolio/edit', ['name' => 'Bob can still'])->status);
        $this->assertSame(51, $count(), 'the limit is for each member');
    }

    // Catches: a portfolio that grows without end: the 501st post is refused, with the reason, and the list stays as it was.
    public function testAPortfolioHoldsAtMostFiveHundredPosts(): void
    {
        $this->member('alice');
        $post = $this->post('alice', 'The 501st');
        $others = array_map(static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 500));
        $id = $this->portfolio('alice', 'Full', $others);

        $this->assertSame(302, $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'add', 'object' => $post])->status);

        $this->assertCount(500, $this->items($id));
        $this->assertNotContains($post, $this->items($id));
        $this->assertStringContainsString('500 posts at most', $this->get('profile/alice/portfolio/full', 'alice')->body);
    }

    /**
     * The ways a post stops being visible.
     *
     * @return array<string, array{string}> Each case is named for the change and holds its kind: private (the owner makes it private) or removed (a moderator removes it).
     */
    public static function waysAPostStopsBeingVisible(): array
    {
        return ['it turns private' => ['private'], 'a moderator takes it down' => ['removed']];
    }

    // Catches: a post that was fine when it was added and has since gone private or been taken down still being listed, counted or named for a visitor, in
    // the page or in the JSON, JSONP and RSS forms (which print what the page was given), or in the tags in the head of the page.
    /**
     * A post that stops being visible (turned private, or taken down by a moderator) is gone from every form of the portfolio page.
     *
     * @dataProvider waysAPostStopsBeingVisible
     */
    public function testAPostThatStopsBeingVisibleLeavesEveryFormOfThePage(string $change): void
    {
        $this->member('alice');
        $keep = $this->post('alice', 'Zebra stays');
        $go = $this->post('alice', 'Giraffe goes');
        $this->portfolio('alice', 'Mixed', [$keep, $go]);
        $this->assertStringContainsString('Giraffe goes', $this->get('profile/alice/portfolio/mixed')->body, 'it is there to begin with');

        $hide = '\\Idno\\Core\\Idno::site()->db()->setIgnoreAccess(true); $p = \\Idno\\Common\\Entity::getByID(' . $this->literal($go) . ');'
            . ($change === 'private' ? ' $p->setAccess($p->getOwnerID());' : ' $p->moderate(\\Idno\\Common\\Entity::MODERATION_REMOVED);') . ' $p->save(true);';
        $this->runInSite($hide);

        foreach (['', '?_t=json', '?_t=jsonp&callback=cb', '?_t=rss'] as $form) {
            $page = $this->get('profile/alice/portfolio/mixed' . $form);
            $this->assertSame(200, $page->status, $form);
            $this->assertStringContainsString('Zebra stays', $page->body, $form);
            $this->assertStringNotContainsString('Giraffe', $page->body, 'not its text ' . $form);
            $this->assertStringNotContainsString($go, $page->body, 'not its id ' . $form);
        }
        $html = $this->get('profile/alice/portfolio/mixed');
        $this->assertStringContainsString('data-portfolio-count="1"', $html->body);
        $this->assertStringNotContainsString('Giraffe', (string) strstr($html->body, '</head>', true), 'the description and Open Graph tags');

        $json = (array) json_decode($this->get('profile/alice/portfolio/mixed?_t=json')->body, true);
        $this->assertSame([$keep], array_column((array) $json['items'], 'id'));
        $this->assertSame([$keep], $json['portfolio']['items']);
        $this->assertSame(1, $json['count']);

        $list = $this->get('profile/alice/portfolios?_t=json');
        $this->assertStringNotContainsString($go, $list->body);
        $this->assertArrayNotHasKey('items', ((array) json_decode($list->body, true))['portfolios'][0], 'the list names no posts: it would load every post of every portfolio');
        $this->assertStringNotContainsString('Giraffe', $this->get('profile/alice/portfolios')->body);
    }

    // Catches: a request that names no post, or something that is not a post (a member, a portfolio, a value that is no record id), filing it in a portfolio
    // or getting a picker for it.
    public function testAnItemThatIsNotAPostIsRefused(): void
    {
        $alice = $this->member('alice');
        $id = $this->portfolio('alice', 'Strict');
        $other = $this->portfolio('alice', 'Other');

        foreach (['', '0', 'not an id', '../../etc/passwd', str_repeat('a', 100), $alice, $other, $id, '00000000-0000-4000-8000-000000000000'] as $object) {
            $this->assertSame(302, $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'add', 'object' => $object])->status);
            $this->assertSame([], $this->items($id), 'filed: ' . $object);
            if ($object !== '' && $object !== '0') {
                $this->assertSame(404, $this->get('portfolio/pick?object=' . rawurlencode($object), 'alice')->status, 'a picker for: ' . $object);
            }
        }
    }

    // Catches: a "move up" that swaps a post with one the owner cannot see (a post taken down), so the button looks as if it did nothing.
    public function testMovingAPostStepsOverOnesTheOwnerCannotSee(): void
    {
        $this->member('alice');
        $a = $this->post('alice', 'Post A');
        $gone = $this->post('alice', 'Taken down', 'PUBLIC', 'removed');
        $b = $this->post('alice', 'Post B');
        $id = $this->portfolio('alice', 'Steps', [$a, $gone, $b]);

        $this->submit('alice', 'portfolio/items/' . $id, ['action' => 'up', 'object' => $b]);

        $items = $this->items($id);
        $this->assertLessThan(array_search($a, $items, true), array_search($b, $items, true), 'B is now shown above A');
        $this->assertSame(0, array_search($b, $items, true));
    }

    // Catches: the plugin's style sheet and script weighing on every page of a site, for visitors who never see a portfolio, and a page that needs them
    // (a portfolio, a profile, anything a signed-in member's "Add to portfolio" menu is on) arriving without them.
    public function testTheStyleSheetAndScriptComeOnlyWhereTheyAreUsed(): void
    {
        $this->member('alice');
        $this->portfolio('alice', 'Shown', [$this->post('alice', 'A post')]);
        $has = fn (string $path, ?string $who = null): bool => str_contains($this->get($path, $who)->body, 'IdnoPlugins/Portfolios/css/portfolios.css');

        $this->assertFalse($has(''), 'the home page, for a visitor');
        $this->assertFalse($has('content/all'), 'a stream, for a visitor');
        $this->assertTrue($has('profile/alice'), 'a profile');
        $this->assertTrue($has('profile/alice/portfolios'));
        $this->assertTrue($has('profile/alice/portfolio/shown'));
        $this->assertTrue($has('', 'alice'), 'the home page, for a member whose posts have the menu');
    }
}
