<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Tests;

use Tests\Characterisation\SiteResponse;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A private site with the Portfolios plugin enabled, members, and helpers to make posts and portfolios and to post forms with the form token. Not a test.
 */
abstract class PortfoliosSiteTestCase extends PrivateSiteTestCase
{
    use LogsIn;

    protected const PASSWORD = 'correct-horse-battery-9';

    /** @var array<string, string> handle => session cookie */
    private array $cookies = [];

    /** Forgets the cached sessions and turns the Portfolios plugin on in the test site. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("Portfolios");'));
    }

    /** Adds a member (an administrator when asked) and returns the member's record id. */
    protected function member(string $handle, bool $admin = false): string
    {
        $this->addUser($handle, self::PASSWORD, null, $admin);

        return $this->idOf($handle);
    }

    /** The record id of the member with this handle. */
    protected function idOf(string $handle): string
    {
        return (string) $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getID();');
    }

    /** The session cookie of the member, logged in on first use and kept for the rest of the test. */
    protected function cookie(string $handle): string
    {
        return $this->cookies[$handle] ??= $this->loginCookie($handle, self::PASSWORD);
    }

    /**
     * A post of the member (a status update) and its record id. `$access` is PUBLIC, SITE or PRIVATE (the member alone); `$state` is `published`, `draft` or
     * `removed` (taken down by a moderator).
     */
    protected function post(string $handle, string $body, string $access = 'PUBLIC', string $state = 'published'): string
    {
        return (string) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' $s = new \IdnoPlugins\Status\Status(); $s->body = ' . $this->literal($body) . '; $s->setOwner($u);'
            . ' $s->setAccess(' . $this->literal($access) . ' === "PRIVATE" ? $u->getID() : ' . $this->literal($access) . ');'
            . ' $s->setPublishStatus(' . $this->literal($state) . ' === "draft" ? "draft" : "published"); $s->created = time();'
            . ' $s->setSlugResilient(' . $this->literal($body) . '); $s->save(true);'
            . ($state === 'removed' ? ' $s->moderate(\Idno\Common\Entity::MODERATION_REMOVED); $s->save(true);' : '')
            . ' return $s->getID();'
        );
    }

    /**
     * A portfolio of the member holding these posts, in this order, and its record id. It is published unless it is asked to be a draft. Made as the code
     * makes one, so its slug is what the name gives.
     *
     * @param list<string> $items the record ids of the posts the portfolio holds, in the order they are shown
     */
    protected function portfolio(string $handle, string $name, array $items = [], bool $draft = false): string
    {
        return (string) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' $p = new \IdnoPlugins\Portfolios\Portfolio(); $p->setOwner($u); $p->setName(' . $this->literal($name) . ');'
            . ' $p->setPublishStatus(' . ($draft ? '"draft"' : '"published"') . ');'
            . ' $p->items = ' . 'json_decode(' . $this->literal((string) json_encode($items)) . ', true)' . '; $p->save(true); return $p->getID();'
        );
    }

    /**
     * The posts a portfolio holds, read from the stored portfolio.
     *
     * @return list<string> the record ids of the posts a portfolio holds, in order
     */
    protected function items(string $portfolioId): array
    {
        return (array) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($portfolioId) . ')->getItemIds();');
    }

    /** A GET of the path, signed in as the member when a handle is given and as a visitor when it is null. */
    protected function get(string $path, ?string $handle = null): SiteResponse
    {
        return $this->site()->request('GET', $path, $handle === null ? [] : ['Cookie' => $this->cookie($handle)]);
    }

    /**
     * A POST by the member with the session's form token, read from a page that holds a form (the new-portfolio form, or the form of `$tokenPage` that posts to
     * `$tokenAction`: a member who has all the portfolios they may have is not given the new-portfolio form).
     *
     * @param array<string, string|list<string>> $fields the form fields to send, by name
     */
    protected function submit(string $handle, string $path, array $fields, string $tokenPage = 'portfolio/edit', string $tokenAction = 'portfolio/edit'): SiteResponse
    {
        $cookie = $this->cookie($handle);
        $page = $this->site()->request('GET', $tokenPage, ['Cookie' => $cookie]);

        return $this->site()->request('POST', $path, ['Cookie' => $cookie], self::formToken($page->body, $tokenAction) + $fields);
    }
}
