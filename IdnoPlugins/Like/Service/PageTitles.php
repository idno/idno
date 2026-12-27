<?php

declare(strict_types=1);

namespace IdnoPlugins\Like\Service;

use Idno\Core\UrlValidator;
use Idno\Http\Client\BoundedBody;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Finds the title of a page on another site, for the bookmark form to fill in. The address is one a member typed, so the page is fetched
 * through the remote client, which refuses the site's own network (loopback, private and reserved addresses, on every redirect too), and
 * only as much of it as a title needs is read.
 */
final class PageTitles
{
    /** The most of a page that is read. */
    private const MAX_BYTES = 524288;

    private const TIMEOUT_SECONDS = 10;

    /**
     * @param HttpClientInterface $remoteClient The client used for fetching the pages, which are at addresses another party supplied
     */
    public function __construct(private readonly HttpClientInterface $remoteClient)
    {
    }

    /**
     * The title of the page at an address; empty when the address is not an http or https one, the page cannot be fetched, it answers with an error or it has no title.
     */
    public function titleOf(string $url): string
    {
        $url = UrlValidator::httpUrl($url);
        if ($url === '') {
            return '';
        }
        try {
            $response = $this->remoteClient->request('GET', $url, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS * 2,
                'headers' => ['Accept' => 'text/html, application/xhtml+xml'],
            ]);
            if ($response->getStatusCode() >= 400) {
                $response->cancel();

                return '';
            }

            return self::fromHtml(BoundedBody::read($this->remoteClient, $response, self::MAX_BYTES));
        } catch (\Throwable) {
            return '';
        }
    }

    /** The text of the first `<title>` element of a page. */
    public static function fromHtml(string $html): string
    {
        if (preg_match('#<title>(.*?)</title>#siu', $html, $title) !== 1) {
            return '';
        }

        return html_entity_decode($title[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
