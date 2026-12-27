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
 * Adapts the home page's stream of posts to the legacy application: which content types to list, which page of posts to show, what the page is
 * called, and what the signed-in member can create. The finders are the legacy `Entity::countFromX()` and `getFromX()`, which apply the viewer's
 * access rules and list only published posts.
 */
final class LegacyHomeStream implements HomeStream
{
    /**
     * Whether the site has any account yet.
     */
    public function siteHasUsers(): bool
    {
        return (bool) User::get();
    }

    /**
     * The one administrator of a single-user site, or null when the site is not single-user or does not have exactly one administrator (that is logged as a warning).
     */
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

    /**
     * Whether the site is set up as a single-user site.
     */
    public function isSingleUser(): bool
    {
        return (bool) Idno::site()->config()->single_user;
    }

    /**
     * An administrator account, or null when the site has none.
     */
    public function firstAdministrator(): ?User
    {
        $user = User::getOne(['admin' => true]);

        return $user instanceof User ? $user : null;
    }

    /**
     * The site's configured address.
     */
    public function siteAddress(): string
    {
        return (string) Idno::site()->config()->url;
    }

    /**
     * Chooses the content type classes to list. The path of a friendly address (`note/photo`, or `all`) names categories of content; otherwise the `$requested`
     * classes are used, kept only if the site registers them; otherwise, when there is no search query, the types the site chose for its home page. When
     * that leaves none, every registered type is used. Returns the classes as `types` and the friendly names given as `friendly`.
     */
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

    /**
     * One page of published posts of the given types, matching the search `$query` when there is one: the posts as `items` and the total number as `count`.
     */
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

    /**
     * The content types the signed-in member can start a post of, as a list, or false when nobody is signed in.
     */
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

    /**
     * The title and description of the home page: the ones the administrator set, else the site's title and a default description.
     */
    public function titles(): array
    {
        $config = Idno::site()->config();
        $description = !empty($config->description) ? $config->description : Idno::site()->language()->_('An independent social website, powered by Idno.');
        $title = !empty($config->homepagetitle) ? $config->homepagetitle : $config->title;

        return ['title' => $title, 'description' => $description];
    }

    /**
     * The time of a post, as an HTTP date.
     *
     * @param int $timestamp A Unix timestamp
     *
     * @return string The time as an RFC 2616 date
     */
    public function lastModified(int $timestamp): string
    {
        return Time::timestampToRFC2616($timestamp);
    }
}
