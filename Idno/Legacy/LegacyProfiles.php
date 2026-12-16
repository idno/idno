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
 * What the profile page asks the site, over the legacy application: what `Idno\Pages\User\View` asked, moved here unchanged, so the same lookups are made in
 * the same order and the same database statements are sent.
 */
final class LegacyProfiles implements Profiles
{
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

    public function stream(User $user, array $types, int $offset): array
    {
        $criteria = ['owner' => $user->getID(), 'publish_status' => 'published'];
        $count = Entity::countFromX($types, $criteria);
        $items = Entity::getFromX($types, $criteria, [], Idno::site()->config()->getItemsPerPage(), $offset);

        return ['items' => $items, 'count' => (int) $count];
    }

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

    public function countPosts(User $user, array $classes): int
    {
        return (int) Entity::countFromX($classes, ['owner' => $user->getID(), 'publish_status' => 'published']);
    }

    public function title(User $user): string
    {
        return (string) $user->getTitle();
    }

    public function siteTitle(): string
    {
        return (string) Idno::site()->config()->title;
    }

    public function updated(User $user): int
    {
        $updated = $user->updated;

        return is_numeric($updated) ? (int) $updated : 0;
    }

    public function handle(User $user): string
    {
        return (string) $user->getHandle();
    }

    public function saveFromInput(User $user): bool
    {
        return (bool) $user->saveDataFromInput();
    }

    public function canEdit(User $user): bool
    {
        return (bool) $user->canEdit();
    }

    public function url(User $user): string
    {
        return (string) $user->getURL();
    }

    public function referrer(PageContext $page): string
    {
        return \Idno\Http\RedirectTarget::sanitize($page->request()->headers->get('Referer') ?? '', \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL());
    }
}
