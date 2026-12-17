<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Tests;

/**
 * The rules of the record: addresses, what may go in, and what an upgraded 1.9 portfolio looks like to the plugin.
 */
final class PortfolioTest extends PortfoliosSiteTestCase
{
    // Catches: two portfolios with one name sharing an address (one hides the other), another member's slug clashing, a name with no letters having no address,
    // and an address that changes when the portfolio is renamed (links to it break).
    public function testAddressesAreUniqueStableAndAlwaysThere(): void
    {
        $this->member('alice');
        $this->member('bob');
        $first = $this->portfolio('alice', 'My Work');
        $second = $this->portfolio('alice', 'My Work');
        $theirs = $this->portfolio('bob', 'My Work');
        $bare = $this->portfolio('alice', '日本語');

        $keys = (array) $this->runInSite('$k = fn ($id) => \Idno\Common\Entity::getByID($id)->getAddressKey(); return [' . implode(', ', array_map(fn ($id) => '$k(' . $this->literal($id) . ')', [$first, $second, $theirs, $bare])) . '];');
        $this->assertSame(['my-work', 'my-work-2', 'my-work', $bare], $keys);
        $this->assertSame(200, $this->get('profile/alice/portfolio/' . $bare)->status, 'a name with no letters is reached by its id');

        $this->runInSite('$p = \Idno\Common\Entity::getByID(' . $this->literal($first) . '); $p->setName("Renamed"); $p->save(true);');
        $this->assertSame(200, $this->get('profile/alice/portfolio/my-work')->status, 'the address stays');
    }

    // Catches: a portfolio holding another member's post, a duplicate, a member or a portfolio filed as a post, and a portfolio that grows without end.
    public function testOnlyTheOwnersOwnPostsGoInOnceEach(): void
    {
        $this->member('alice');
        $this->member('bob');
        $mine = $this->post('alice', 'Mine');
        $theirs = $this->post('bob', 'Theirs');
        $id = $this->portfolio('alice', 'Rules');

        $result = (array) $this->runInSite(
            '$p = \Idno\Common\Entity::getByID(' . $this->literal($id) . ');'
            . ' $mine = \Idno\Common\Entity::getByID(' . $this->literal($mine) . '); $theirs = \Idno\Common\Entity::getByID(' . $this->literal($theirs) . ');'
            . ' return [$p->addItem($mine), $p->addItem($mine), $p->addItem($theirs), $p->addItem(\Idno\Entities\User::getByHandle("alice")), $p->addItem($p), $p->getItemIds()];'
        );
        $this->assertSame([true, false, false, false, false, [$mine]], $result);
    }

    // Catches: a portfolio an upgrade left with a public address instead of a record id (a post the upgrade could not match) crashing its page or showing
    // something other than the posts that were matched.
    public function testAnUpgradedPortfolioListsTheMatchedPostsAndIgnoresWhatNamesNoPost(): void
    {
        $this->member('alice');
        $matched = $this->post('alice', 'Matched by the upgrade');
        $id = $this->portfolio('alice', 'Upgraded', ['https://old.example/2023/a-deleted-post', $matched]);

        $page = $this->get('profile/alice/portfolio/upgraded');

        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Matched by the upgrade', $page->body);
        $this->assertStringContainsString('data-portfolio-count="1"', $page->body);
        $this->assertSame([$matched], $this->items($id), 'a value that is no record id is not kept');
    }

    // Catches: a long name or description being stored whole, and control characters or invalid text getting into a name.
    public function testNameAndDescriptionAreTrimmedAndCapped(): void
    {
        $this->member('alice');
        $result = (array) $this->runInSite(
            '$p = new \IdnoPlugins\Portfolios\Portfolio();'
            . ' $ok = $p->setName("  Hello\n\x07 world " . str_repeat("x", 300)); $p->setDescriptionText(str_repeat("d", 5000));'
            . ' return [$ok, mb_strlen($p->title), str_contains($p->title, "\x07"), str_contains($p->title, "\n"), mb_strlen($p->getDescriptionText()), $p->setName("  \x07 "), $p->title === null ? "" : substr($p->title, 0, 11)];'
        );
        $this->assertSame([true, 100, false, false, 2000, false, 'Hello world'], $result);
    }
}
