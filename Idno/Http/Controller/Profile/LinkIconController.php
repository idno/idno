<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\IdnoTwigExtension;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The icon of one of the websites a member's profile links to: `/profile/<handle>/link-icon/<site>`, where `<site>` is the host (and port) of one of the
 * member's own web addresses, as the profile draws it. The site fetches and keeps the picture (`LinkIcons`), so a visitor's browser never asks the other
 * website. A site the member's profile does not link to is never fetched: it is the 404 page, as is a handle nobody has. A site that has no picture the
 * profile may show is answered with the site's own globe, so the profile never shows a broken picture.
 */
#[AsController]
final class LinkIconController
{
    /** The globe a link with no icon of its own shows (Lucide's `globe`, grey) */
    public const FALLBACK = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#6b7280" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/></svg>';

    /**
     * Keeps the renderer, the profile lookup, the store of fetched icons and the Twig extension that decides which links a profile may show.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Profiles $profiles,
        private readonly LinkIcons $icons,
        private readonly IdnoTwigExtension $links,
    )
    {
    }

    /**
     * The icon of a website a member's profile links to, as an image the browser keeps; the site's globe when the website has none.
     */
    #[Route('/{lead}profile/{handle}/link-icon/{site}{slash}', name: 'idno_profile_link_icon', requirements: ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+', 'site' => '[a-z0-9.\-]+(?::[0-9]{1,5})?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'Idno\Pages\User\LinkIcon')]
    public function icon(PageContext $page, string $handle, string $site): Response
    {
        $user = !in_array($handle, ['', '0'], true) ? $this->profiles->byHandle($handle) : null;
        $origin = $user !== null ? $this->originOf($user->profile ?? null, $site) : null;
        if ($origin === null) {
            return $this->renderer->notFound($page);
        }

        // The icon may have to be fetched from the other website: the visitor's other requests do not wait on it
        $this->profiles->releaseSession();
        $icon = $this->icons->icon($origin);
        // Kept by the browser for a day (an hour for the globe, so that a picture the site finds later shows), and by no shared cache: on a private site
        // only its members may see it
        $page->setCaching(['Cache-Control' => 'private, max-age=' . ($icon !== null ? 86400 : 3600)]);
        // A picture is shown, never run: no script, no form, an origin of its own
        $page->addHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");

        return new Response($icon['bytes'] ?? self::FALLBACK, 200, [
            'Content-Type' => $icon['type'] ?? 'image/svg+xml',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The origin (`https://werd.io`) of the member's first web address whose site is `$site`, as the profile draws it; null when none is.
     */
    private function originOf(mixed $profile, string $site): ?string
    {
        $addresses = is_array($profile) && is_iterable($profile['url'] ?? null) ? $profile['url'] : [];
        foreach ($addresses as $address) {
            if (!is_string($address) || $address === '') {
                continue;
            }
            $link = $this->links->profileLink($address);
            if ($link['site'] !== '' && $link['site'] === $site) {
                return strtolower((string) parse_url($link['url'], PHP_URL_SCHEME)) . '://' . $site;
            }
        }

        return null;
    }
}
