<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Http\Controller\Member\MemberLists;

/**
 * Adapts the member's own lists (their drafts) to the legacy application. It answers for the member the session holds, and the page is served only
 * to a signed-in member.
 */
final class LegacyMemberLists implements MemberLists
{
    /**
     * One page of the signed-in member's unpublished drafts, newest first as the store orders them: the posts as `items` and the total number as `total`.
     */
    public function drafts(int $count, int $offset): array
    {
        $criteria = ['publish_status' => 'draft', 'owner' => Idno::site()->session()->currentUser()->getID()];
        $items = Entity::getFromAll($criteria, [], $count, $offset);
        $total = Entity::countFromAll($criteria);

        return ['items' => is_array($items) ? $items : [], 'total' => (int) $total];
    }
}
