<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Service;

use Idno\Common\Entity;
use Idno\Core\DataConcierge;
use Idno\Entities\User;
use IdnoPlugins\Portfolios\Portfolio;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Finding portfolios, and the one thing done to all of them: taking a deleted post out. What a viewer may see is the portfolio's own `canRead()`.
 */
#[Autoconfigure(public: true)]
final class Portfolios
{
    /** The most portfolios of one member that are looked at together: a wide margin above what a member may make (a site upgraded from 1.x may hold more) */
    private const LIMIT = 200;

    /** Takes the data concierge, whose access check is lifted to count a member's portfolios. */
    public function __construct(private readonly DataConcierge $db)
    {
    }

    /**
     * A member's portfolios that the current viewer may see (all of them for the member and for administrators, the published ones for anyone else), newest
     * first. A member makes at most `Portfolio::MAX_PORTFOLIOS`; the limit is a wide margin above that.
     *
     * @param User $owner The member whose portfolios are listed.
     * @param int  $limit The most portfolios to look at.
     *
     * @return list<Portfolio> The portfolios the viewer may read, newest first; empty when there are none.
     */
    public function forOwner(User $owner, int $limit = self::LIMIT): array
    {
        $found = Portfolio::get(['owner' => (string) $owner->getID()], [], $limit) ?: [];

        return array_values(array_filter($found, static fn ($portfolio): bool => $portfolio instanceof Portfolio && $portfolio->canRead()));
    }

    /** How many portfolios this member has, drafts too. */
    public function countFor(User $owner): int
    {
        $before = $this->db->getIgnoreAccess();
        $this->db->setIgnoreAccess(true);
        try {
            return Portfolio::count(['owner' => (string) $owner->getID()]);
        } finally {
            $this->db->setIgnoreAccess($before);
        }
    }

    /** May this member make another portfolio? At most `Portfolio::MAX_PORTFOLIOS`. */
    public function mayMakeAnother(User $owner): bool
    {
        return $this->countFor($owner) < Portfolio::MAX_PORTFOLIOS;
    }

    /** Has this member a published portfolio? */
    public function hasPublished(User $owner): bool
    {
        return !empty(Portfolio::get(['owner' => (string) $owner->getID(), 'publish_status' => 'published'], [], 1));
    }

    /** The portfolio of this member that an address names, by slug or by id, if the current viewer may see it. */
    public function findFor(User $owner, string $key): ?Portfolio
    {
        if ($key === '' || strlen($key) > 255) {
            return null;
        }
        $portfolio = Portfolio::getOne(['owner' => (string) $owner->getID(), 'portfolio_slug' => $key]);
        if (!($portfolio instanceof Portfolio)) {
            $portfolio = $this->byId($key);
        }
        if (!($portfolio instanceof Portfolio) || (string) $portfolio->getOwnerID() !== (string) $owner->getID() || !$portfolio->canRead()) {
            return null;
        }

        return $portfolio;
    }

    /** The portfolio with this id, if there is one and the current viewer may see it. */
    public function byId(string $id): ?Portfolio
    {
        if (!Portfolio::isId($id)) {
            return null;
        }
        $portfolio = Entity::getByID($id);

        return $portfolio instanceof Portfolio && $portfolio->canRead() ? $portfolio : null;
    }

    /** A post named by its record id in a request, if the viewer may read it. */
    public function post(string $id): ?Entity
    {
        if (!Portfolio::isId($id)) {
            return null;
        }
        $post = Entity::getByID($id);

        return $post instanceof Entity && !($post instanceof Portfolio) && !($post instanceof User) && $post->canRead() ? $post : null;
    }

    /**
     * Take a deleted post out of the portfolios that hold it. A portfolio holds only its owner's own posts, so only the portfolios of the post's owner are
     * looked at: a member has at most `Portfolio::MAX_PORTFOLIOS` of them (the lookup is by owner, an indexed field, and is as wide as the list of portfolios).
     */
    public function removeFromOwnersPortfolios(string $postId, string $ownerId): void
    {
        if (!Portfolio::isId($postId) || !Portfolio::isId($ownerId)) {
            return;
        }
        $before = $this->db->getIgnoreAccess();
        $this->db->setIgnoreAccess(true);
        try {
            foreach (Portfolio::get(['owner' => $ownerId], [], self::LIMIT) ?: [] as $portfolio) {
                if ($portfolio instanceof Portfolio && $portfolio->removeItem($postId)) {
                    $portfolio->save(true);
                }
            }
        } finally {
            $this->db->setIgnoreAccess($before);
        }
    }
}
