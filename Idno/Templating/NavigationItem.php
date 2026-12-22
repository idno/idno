<?php

declare(strict_types=1);

namespace Idno\Templating;

/**
 * Which item of the side navigation (`shell/nav`) is the page being served.
 *
 * The decision is made once, from the page (its name, its status, what it was asked for), never from the address: the site may live in a
 * subdirectory and an address carries a query string. At most one item is current. A page that belongs to no item (a post's own page, its
 * edit page, the compose page, someone else's profile, an error page) marks none. The items are named by a key: `home`, `profile`, `search`,
 * `drafts`, `settings`, `admin`, `login`.
 */
final class NavigationItem
{
    /**
     * The key of the navigation item the page belongs to, or an empty string when it belongs to none.
     *
     * @param string       $pageName        The name of the page (the legacy page class whose page is drawn: `SitePage::$name`)
     * @param int          $status          The status the page answers with
     * @param string       $search          The search the page was asked for (`q`), if any
     * @param list<string> $arguments       The route's arguments (the first of a profile's is the handle)
     * @param string|null  $viewerHandle    The handle of the signed-in member
     * @param bool         $accountPage     The page is under /account/
     * @param bool         $settingsPage    The page is under /account/ or /admin/
     */
    public static function of(string $pageName, int $status, string $search, array $arguments, ?string $viewerHandle, bool $accountPage, bool $settingsPage): string
    {
        // An error page (not found, gone, refused) is not the page of any item. The not-found and refused pages are drawn by the home page
        // class, which would count as Home.
        if ($status >= 400) {
            return '';
        }
        $pageName = ltrim($pageName, '\\');

        // The home feed and its content-type views. A search, and a tag page, which the site answers with a search, are drawn by the same page
        if ($pageName === 'Idno\\Pages\\Homepage') {
            return trim($search) !== '' ? 'search' : 'home';
        }

        // A member's profile and its edit page: current only on the viewer's own profile
        if ($pageName === 'Idno\\Pages\\User\\View' || $pageName === 'Idno\\Pages\\User\\Edit') {
            $handle = (string) ($arguments[0] ?? '');

            return $handle !== '' && $viewerHandle !== null && strcasecmp($handle, $viewerHandle) === 0 ? 'profile' : '';
        }

        if ($pageName === 'Idno\\Pages\\Drafts') {
            return 'drafts';
        }

        if ($pageName === 'Idno\\Pages\\Session\\Login') {
            return 'login';
        }

        // Pages under /account/, which includes those that plugins add; then the rest of the pages of the settings kind are the administrator's
        if ($accountPage) {
            return 'settings';
        }

        return $settingsPage ? 'admin' : '';
    }
}
