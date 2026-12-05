<?php

declare(strict_types=1);

namespace IdnoPlugins\Like\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Like\Service\PageTitles;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `/like/callback/?url=...`: the title of the page at an address, as JSON, for the bookmark form to fill in. For a signed-in member; a request with
 * no address is answered with nothing, and a title of more than 128 bytes is not offered.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class CallbackController
{
    private const MAX_TITLE_BYTES = 128;

    public function __construct(
        private readonly PageTitles $titles,
        private readonly PageRenderer $renderer,
        private readonly TemplateTranslation $translation,
        private readonly LoggerInterface $logger,
    )
    {
    }

    #[Route('/{lead}like/callback{slash}', name: 'callback', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Like\Pages\Callback', defaultType: 'json')]
    public function __invoke(PageContext $page): Response
    {
        $url = $page->text('url');
        if ($url === '') {
            return new Response('', $page->status());
        }

        $this->logger->debug('Attempting to pull title from ' . self::forLog($url));
        $title = $this->titles->titleOf($url);
        $this->logger->debug('Title has been pulled: ' . self::forLog($title));

        if (strlen($title) > self::MAX_TITLE_BYTES) {
            $title = '';    // Don't return overlong titles
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('URL to page title callback'),
            'body' => '',
            'value' => trim($title),
        ]);
    }

    /** A value from a request or from another site, for a log line: control characters replaced and at most 200 bytes. */
    private static function forLog(string $value): string
    {
        return substr((string) preg_replace('/[\x00-\x1F\x7F]/', '?', $value), 0, 200);
    }
}
