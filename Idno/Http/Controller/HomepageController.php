<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Home\HomePages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The home page: the site's root and the streams under `/content/`. Both routes are the page `Idno\Pages\Homepage`, the name its body class and its
 * page events have always carried. The feeds, the search and the tags are the same page under other addresses, so they fire the home page's events once
 * and draw its body class.
 */
#[AsController]
final class HomepageController
{
    /**
     * Takes the service that holds the logic of the home page and its streams.
     */
    public function __construct(private readonly HomePages $pages)
    {
    }

    /**
     * The site's front page: the newest posts the viewer may read, a page at a time. A plugin may replace it by listening to `homepage/replace`.
     */
    #[Route('/{slash}', name: 'idno_home', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Homepage')]
    public function home(PageContext $page): Response
    {
        // the one action that serves the site's root as the home page: the one a plugin may replace
        return $this->pages->home($page, root: true);
    }

    /**
     * The stream of the content types the path names (`/content/note/article`), a page at a time.
     *
     * @param string $types the content types the path names, as written (`note/article`, `all`, or a name in another language: its bytes beyond ASCII
     *                      are taken as they are, and a name that is not text is no page)
     */
    #[Route('/{lead}content/{types}{slash}', name: 'idno_content', requirements: ['lead' => '/?', 'slash' => '/?', 'types' => '[A-Za-z\x80-\xFF\-/]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'Idno\Pages\Homepage')]
    public function content(PageContext $page, string $types): Response
    {
        return $this->pages->content($page, $types);
    }

    /**
     * The home page's stream as a feed: RSS unless the request names another template type (`?_t=json`; an `Accept` header does not choose).
     */
    #[Route('/{lead}feed.xml{slash}', name: 'idno_feed_xml', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[Route('/{lead}feed{slash}', name: 'idno_feed', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[Route('/{lead}rss.xml{slash}', name: 'idno_rss_xml', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Homepage', defaultType: 'rss')]
    public function feed(PageContext $page): Response
    {
        return $this->pages->feed($page);
    }

    /**
     * A search, sent to the home page's own (`/?q=`).
     */
    #[Route('/{lead}search{slash}', name: 'idno_search', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Homepage')]
    public function search(PageContext $page): Response
    {
        return $this->pages->search($page);
    }

    /**
     * The posts with a hashtag. The route takes the rest of the path as the tag (anything but white space, as the legacy pattern did, and any
     * byte: the path need not be UTF-8); the tag itself is read from the path as it was sent.
     */
    #[Route('/{lead}tag/{tag}', name: 'idno_tag', requirements: ['lead' => '/?', 'tag' => '[^\s]+'], defaults: ['lead' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'Idno\Pages\Homepage')]
    public function tag(PageContext $page): Response
    {
        return $this->pages->tag($page);
    }
}
