<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Core\Time;
use Idno\Entities\User;
use Idno\Http\Controller\Home\HomeStream;

/**
 * The home stream over the legacy application: what `Idno\Pages\Homepage` asked the site, moved here unchanged, so the same statements are
 * made in the same order and the same lines are logged. The finders are the legacy `Entity::countFromX()` and `getFromX()`, whose
 * access rules and publish-status rule are the viewer's.
 */
final class LegacyHomeStream implements HomeStream
{
    public function siteHasUsers(): bool
    {
        return (bool) User::get();
    }

    public function singleUserOwner(): ?User
    {
        if (!Idno::site()->config()->single_user) {
            return null;
        }
        $owners = User::get(['admin' => true]);
        if (!empty($owners) && count($owners) === 1) {
            return $owners[0];
        }
        $number = 0;
        if (!empty($owners)) {
            $number = count($owners);
        }
        Idno::site()->logging()->warning("Expected exactly 1 admin user for single-user site; got $number");

        return null;
    }

    public function isSingleUser(): bool
    {
        return (bool) Idno::site()->config()->single_user;
    }

    public function firstAdministrator(): ?User
    {
        $user = User::getOne(['admin' => true]);

        return $user instanceof User ? $user : null;
    }

    public function siteAddress(): string
    {
        return (string) Idno::site()->config()->url;
    }

    public function types(?string $friendly, string|array|null $query, string|array|null $requested): array
    {
        // A request names classes only among the site's content types: any other class (an invitation, a follower) is no
        // kind of post to list, and is dropped as a friendly name that names no type adds none
        $registered = ContentType::getRegisteredClasses();
        $types = $requested === null ? null : array_values(array_filter((array) $requested, static fn ($type): bool => is_string($type) && in_array($type, $registered, true)));
        $friendlyTypes = [];
        if (!empty($friendly)) { // the friendly content-specific URL
            if ($friendlyTypes = explode('/', $friendly)) {
                $friendlyTypes = array_filter($friendlyTypes);
                if (empty($friendlyTypes) && !empty($query)) {
                    $friendlyTypes = ['all'];
                }
                $types = [];
                // Run through the URL parameters and set content types appropriately
                foreach ($friendlyTypes as $friendlyType) {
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
            }
        } elseif (empty($query)) {
            $types = Idno::site()->config()->getHomepageContentTypes();
        }

        if (empty($types)) {
            $types = ContentType::getRegisteredClasses();
        }

        return ['types' => $types, 'friendly' => $friendlyTypes];
    }

    public function page(array $types, string|array|null $query, int $offset): array
    {
        $search = [];
        if (!empty($query)) {
            $search = Idno::site()->db()->createSearchArray($query);
        }
        $search['publish_status'] = 'published';

        $count = Entity::countFromX($types, $search);
        $items = Entity::getFromX($types, $search, [], Idno::site()->config()->getItemsPerPage(), $offset);

        return ['items' => $items, 'count' => $count];
    }

    public function creatableTypes(): array|false
    {
        if (!Idno::site()->session()->isLoggedIn()) {
            return false;
        }
        $create = ContentType::getRegistered();
        // If we can't create an object of this type, hide from the button bar
        foreach ($create as $key => $type) {
            $type->editUrl = $type->getEditURL(); // Helper for API clients: handle flexible site configuration
            if (!$type->createable) {
                unset($create[$key]);
            }
        }

        // A list, whether or not a type is hidden, so the JSON of the page has one shape
        return array_values($create);
    }

    public function titles(): array
    {
        $config = Idno::site()->config();
        $description = !empty($config->description) ? $config->description : Idno::site()->language()->_('An independent social website, powered by Idno.');
        $title = !empty($config->homepagetitle) ? $config->homepagetitle : $config->title;

        return ['title' => $title, 'description' => $description];
    }

    public function lastModified(int $timestamp): string
    {
        return Time::timestampToRFC2616($timestamp);
    }
}
