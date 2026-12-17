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
    public function __construct(private readonly DataConcierge $db)
    {
    }

    /**
     * A member's portfolios that the current viewer may see (all of them for the member and for administrators, the published ones for anyone else), newest
     * first.
     *
     * @return list<Portfolio>
     */
    public function forOwner(User $owner, int $limit = 200): array
    {
        $found = Portfolio::get(['owner' => (string) $owner->getID()], [], $limit) ?: [];

        return array_values(array_filter($found, static fn ($portfolio): bool => $portfolio instanceof Portfolio && $portfolio->canRead()));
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
     * Take a post out of every portfolio, whoever is asking: called when the post is deleted.
     */
    public function removeEverywhere(string $postId): void
    {
        if (!Portfolio::isId($postId)) {
            return;
        }
        $before = $this->db->getIgnoreAccess();
        $this->db->setIgnoreAccess(true);
        try {
            $rounds = 0;
            while (($found = Portfolio::get(['items' => $postId], [], 50)) && $rounds++ < 100) {
                $changed = false;
                foreach ($found as $portfolio) {
                    if ($portfolio instanceof Portfolio && $portfolio->removeItem($postId) && $portfolio->save(true)) {
                        $changed = true;
                    }
                }
                if (!$changed) {
                    break;
                }
            }
        } finally {
            $this->db->setIgnoreAccess($before);
        }
    }
}
