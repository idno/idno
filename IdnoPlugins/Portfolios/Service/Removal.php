<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Service;

use Idno\Common\Entity;
use Idno\Core\Event;
use Idno\Entities\User;
use IdnoPlugins\Portfolios\Portfolio;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * A post that is deleted leaves every portfolio it was in.
 */
#[Autoconfigure(public: true)]
final class Removal
{
    public function __construct(private readonly Portfolios $portfolios)
    {
    }

    public function deleted(Event $event): void
    {
        $data = $event->data();
        $object = is_array($data) ? ($data['object'] ?? null) : null;
        if ($object instanceof Entity && !($object instanceof Portfolio) && !($object instanceof User)) {
            $this->portfolios->removeEverywhere((string) $object->getID());
        }
    }
}
