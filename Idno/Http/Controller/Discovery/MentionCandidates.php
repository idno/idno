<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Discovery;

/**
 * The members an @-mention can name, over the legacy application (`Idno\Legacy\LegacyMentionCandidates`).
 */
interface MentionCandidates
{
    /**
     * Every member as the handle, name and avatar the mention picker shows, after the `search/mentions` event has been triggered for the name typed.
     * Nothing else of a member is given.
     *
     * @param string $username The name typed after the `@`, which the `search/mentions` event is triggered with
     * @return list<array{username: string, name: string, image: string}> One entry per member: the handle, the name shown and the address of the avatar
     */
    public function candidates(string $username): array;
}
