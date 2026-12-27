<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Profile\ProfileKind;
use Idno\Http\Controller\Profile\Profiles;
use Idno\Http\Page\PageContext;

/**
 * Adapts the member's profile page to the legacy application: it finds a member by username, chooses which kinds of post to list, reads one page of the
 * member's published posts, and lists the kinds of post the site has so the profile can offer a link to each.
 */
final class LegacyProfiles implements Profiles
{
    /**
     * The member with this username, or null. A closed account and a member banned with their profile hidden are missing to everyone but an administrator.
     */
    public function byHandle(string $handle): ?User
    {
        $user = User::getByHandle($handle);
        if ($user instanceof User && $user->isClosed() && !Idno::site()->session()->isAdmin()) {
            return null; // an account that is being deleted: its profile is missing to everyone but an administrator
        }
        if ($user instanceof User && $user->isHiddenByBan() && !Idno::site()->session()->isAdmin()) {
            return null; // a member banned with their profile hidden: it answers as if there were no such member
        }

        return $user instanceof User ? $user : null;
    }

    /**
     * The content type classes a profile address lists: `note/photo` names two categories, `all` every type, and null (no path) every registered type.
     */
    public function typesFor(?string $friendly): array
    {
        if ($friendly === null) {
            // everything the member has published: every registered content type, with every class it lists (a stored reply is a status update)
            return ContentType::getRegisteredClasses();
        }
        $types = [];
        // Run through the URL parameters and set content types appropriately
        foreach (array_filter(explode('/', $friendly)) as $friendlyType) {
            if ($friendlyType == 'all') {
                $types = ContentType::getRegisteredClasses();
                break;
            }
            foreach (ContentType::categoryTitleToClasses($friendlyType) as $class) {
                if (!in_array($class, $types, true)) {
                    $types[] = $class;
                }
            }
        }

        return $types;
    }

    /**
     * One page of the member's published posts of the given types: the posts as `items` and the total number as `count`.
     */
    public function stream(User $user, array $types, int $offset): array
    {
        $criteria = ['owner' => $user->getID(), 'publish_status' => 'published'];
        $count = Entity::countFromX($types, $criteria);
        $items = Entity::getFromX($types, $criteria, [], Idno::site()->config()->getItemsPerPage(), $offset);

        return ['items' => $items, 'count' => (int) $count];
    }

    /**
     * The kinds of post the site has, one for each registered content type whose address segment is made of letters and hyphens, in registration order.
     */
    public function kinds(): array
    {
        $kinds = [];
        $seen = [];
        foreach (ContentType::getRegistered() as $contentType) {
            if (!$contentType instanceof ContentType) {
                continue;
            }
            $slug = (string) $contentType->getCategoryTitleSlug();
            // the profile's route takes letters and hyphens only; `all` is the profile itself
            if (!preg_match('/^[a-z\-]+$/', $slug) || isset($seen[$slug]) || $slug === 'all') {
                continue;
            }
            $seen[$slug] = true;
            $kinds[] = new ProfileKind($slug, (string) $contentType->getCategoryTitle(), (string) $contentType->getIconName(), array_values($contentType->getEntityClasses()));
        }

        return $kinds;
    }

    /**
     * How many published posts of these classes the member has.
     */
    public function countPosts(User $user, array $classes): int
    {
        return (int) Entity::countFromX($classes, ['owner' => $user->getID(), 'publish_status' => 'published']);
    }

    /**
     * The member's title: the name shown for the profile.
     */
    public function title(User $user): string
    {
        return (string) $user->getTitle();
    }

    /**
     * The site's title, from its settings.
     */
    public function siteTitle(): string
    {
        return (string) Idno::site()->config()->title;
    }

    /**
     * When the member's record last changed, as a timestamp; 0 when unknown.
     */
    public function updated(User $user): int
    {
        $updated = $user->updated;

        return is_numeric($updated) ? (int) $updated : 0;
    }

    /**
     * The member's handle (username).
     */
    public function handle(User $user): string
    {
        return (string) $user->getHandle();
    }

    /**
     * Saves the member from the form fields of the request. False when the save fails.
     */
    public function saveFromInput(User $user): bool
    {
        return (bool) $user->saveDataFromInput();
    }

    /**
     * Whether the current viewer may edit the member's profile.
     */
    public function canEdit(User $user): bool
    {
        return (bool) $user->canEdit();
    }

    /**
     * Closes the browser's session for the rest of the request, so a slow page does not hold up the member's other requests.
     */
    public function releaseSession(): void
    {
        Idno::site()->session()->finishEarly();
    }

    /**
     * The address of the member's profile page.
     */
    public function url(User $user): string
    {
        return (string) $user->getURL();
    }

    /**
     * The page the visitor came from, if it is one of this site's own addresses, otherwise the site's own address (`RedirectTarget::sanitize()`).
     */
    public function referrer(PageContext $page): string
    {
        return \Idno\Http\RedirectTarget::sanitize($page->request()->headers->get('Referer') ?? '', \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL());
    }
}
