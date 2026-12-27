<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What the plugin's entries in the site menu need to know: whether there is a page the viewer may read, whether a static page is the home page (the
 * posts then need a link of their own), and which of the two entries is the page being served. They only read.
 */
final class StaticPagesTwigExtension extends AbstractExtension
{
    /**
     * @param StoredPages $pages The stored static pages, loaded only when a function needs them
     * @param Homepage $homepage Says whether a static page is the home page, loaded only when needed
     * @param RequestStack $requests The requests, which say which page is being served
     */
    public function __construct(
        #[Autowire(lazy: true)] private readonly StoredPages $pages,
        #[Autowire(lazy: true)] private readonly Homepage $homepage,
        private readonly RequestStack $requests,
    )
    {
    }

    /**
     * The template functions `static_pages_any`, `static_pages_home_is_page` and `static_pages_nav_current`.
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('static_pages_any', $this->any(...)),
            new TwigFunction('static_pages_home_is_page', $this->homeIsPage(...)),
            new TwigFunction('static_pages_nav_current', $this->navCurrent(...)),
        ];
    }

    /** Whether there is a static page the viewer may read. */
    public function any(): bool
    {
        return $this->pages->any();
    }

    /** Whether a static page is the site's home page. */
    public function homeIsPage(): bool
    {
        return $this->homepage->currentId() !== '';
    }

    /** `pages` on the list of pages and on a page, `posts` on the stream of every post, or an empty string anywhere else. */
    public function navCurrent(): string
    {
        $request = $this->requests->getMainRequest();
        if ($request === null) {
            return '';
        }
        if (in_array($request->attributes->get('_route'), ['plugin_staticpages_index', 'plugin_staticpages_view'], true)) {
            return 'pages';
        }

        return rtrim($request->getPathInfo(), '/') === '/content/all' ? 'posts' : '';
    }
}
