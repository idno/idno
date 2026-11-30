<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Core\Event;
use Idno\Core\Idno;
use Idno\Core\UrlValidator;
use Idno\Core\Webmention;
use Idno\Core\Webservice;
use Idno\Http\Controller\Content\Sharing;

/**
 * What the share page asks the site, over the legacy application: the `url/shorten` event, the content type registered for a kind of post, the member's
 * connected Twitter accounts, and the shared page itself. The page is a member's address, so it is fetched only through the remote client
 * (`Webservice::safeSend()`: private and reserved addresses refused on every hop), and only when it is an http or https address; a page that cannot be
 * fetched, or that the remote client refuses, is no page, never an error. The page is fetched once for each address in a request: the kind of post and the reply targets come from the same fetch.
 */
final class LegacySharing implements Sharing
{
    /** @var array<string, array{type: string, targets: list<string>}> */
    private array $probed = [];

    public function shortUrl(string $url): string
    {
        $event = new Event();
        $event->setResponse($url);
        Idno::site()->events()->dispatch('url/shorten', $event);
        $short = $event->response();

        return is_string($short) ? $short : $url;
    }

    public function postTypeOf(string $url): string
    {
        return $this->probe($url)['type'];
    }

    public function replyTargetsOf(string $url): array
    {
        return $this->probe($url)['targets'];
    }

    public function editUrlFor(string $postType): ?string
    {
        $type = ContentType::getRegisteredForIndieWebPostType($postType);

        return $type instanceof ContentType ? (string) $type->getEditURL() : null;
    }

    public function twitterHandlesOfMember(): array
    {
        $user = Idno::site()->session()->currentUser();
        if (!$user || empty($user->twitter) || !is_array($user->twitter)) {
            return [];
        }

        return array_map('strval', array_keys($user->twitter));
    }

    /**
     * @return array{type: string, targets: list<string>}
     */
    private function probe(string $url): array
    {
        if (isset($this->probed[$url])) {
            return $this->probed[$url];
        }
        $found = ['type' => 'note', 'targets' => []];
        if (UrlValidator::httpUrl($url) !== '') {
            $found = $this->read($url, $found);
        }

        return $this->probed[$url] = $found;
    }

    /**
     * @param array{type: string, targets: list<string>} $found
     * @return array{type: string, targets: list<string>}
     */
    private function read(string $url, array $found): array
    {
        // Probe to see if this is something we can parse, before we do
        $headers = [];
        if ($head = Webservice::safeSend('head', $url)) {
            $headers = http_parse_headers($head['header']);
        }
        // With a redirect there can be several content type headers: the final destination's is the last
        if (isset($headers['Content-Type']) && is_array($headers['Content-Type'])) {
            $headers['Content-Type'] = end($headers['Content-Type']);
        }
        // Only the types a microformats parser reads
        if (!isset($headers['Content-Type']) || !is_string($headers['Content-Type']) || !preg_match('/text\/(html|plain)+/', $headers['Content-Type'])) {
            return $found;
        }
        $response = Webservice::safeSend('get', $url);
        if (!$response) {
            return $found;
        }
        $parsed = Webmention::parseContent($response['content']);
        foreach (is_array($parsed) && is_array($parsed['items'] ?? null) ? $parsed['items'] : [] as $item) {
            if (!empty($item['type']) && is_array($item['type'])) {
                if (in_array('h-entry', $item['type'], true)) {
                    $found['type'] = 'reply';
                }
                if (in_array('h-event', $item['type'], true)) {
                    $found['type'] = 'rsvp';
                }
            }
        }
        $targets = Webmention::addSyndicatedReplyTargets($url, [], $response);
        $found['targets'] = array_values(array_filter((array) $targets, 'is_string'));

        return $found;
    }
}
