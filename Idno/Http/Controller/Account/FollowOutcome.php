<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

/** What following a person came to. */
enum FollowOutcome
{
    /** The person is followed now. */
    case Followed;

    /** The member followed the person already: nothing changed. */
    case AlreadyFollowing;

    /** The person was added to the member's following but the member's account could not be stored: it did not last. */
    case NotSaved;
}
