<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Service;

use Idno\Common\Entity;
use Idno\Core\Event;
use Idno\Entities\User;
use IdnoPlugins\Portfolios\Portfolio;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * A post that is deleted leaves the portfolios it was in (its owner's: a portfolio holds only its owner's posts).
 */
#[Autoconfigure(public: true)]
final class Removal
{
    /**
     * Takes the service that finds and changes portfolios.
     */
    public function __construct(private readonly Portfolios $portfolios)
    {
    }

    /**
     * Removes a deleted post from its owner's portfolios. It does nothing for a portfolio or a member that is deleted.
     */
    public function deleted(Event $event): void
    {
        $data = $event->data();
        $object = is_array($data) ? ($data['object'] ?? null) : null;
        if ($object instanceof Entity && !($object instanceof Portfolio) && !($object instanceof User)) {
            $this->portfolios->removeFromOwnersPortfolios((string) $object->getID(), (string) $object->getOwnerID());
        }
    }
}
