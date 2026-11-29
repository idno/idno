<?php

    /**
     * Webmentions endpoint
     */

namespace Idno\Pages\Webmentions {

    /**
     * Class to serve the webmention endpoint
     */
    class Endpoint extends \Idno\Common\Page
    {

        function getContent()
        {
            $t = \Idno\Core\Idno::site()->template();
            $t->__(
                [
                'title' => \Idno\Core\Idno::site()->language()->_('Webmention endpoint'),
                'body' => $t->draw('pages/webmention')
                ]
            )->drawPage();
        }

        /**
         * The longest address a mention may name, in bytes
         */
        const MAX_ADDRESS = 2048;

        /**
         * Receive a mention. The checks come in this order, and a refusal ends the request:
         * the two addresses are well-formed; the target is a page of this site that takes
         * mentions; the page is not the source; and only then the source is checked and
         * fetched, so a mention of an address that names nothing costs no outbound request.
         */
        function post()
        {
            // The sender is another server: whose cookie came with the request makes no difference
            \Idno\Core\Idno::site()->session()->actAsVisitor();

            parse_str(trim(file_get_contents("php://input")), $vars);
            $source = $vars['source'] ?? null;
            $target = $vars['target'] ?? null;

            // Each is one address: text (source[]=x is an array, and no address), not empty,
            // not the same, not too long, and with no white space or control character in it
            if (!is_string($source) || !is_string($target) || $source === '' || $target === '' || $source === $target
                || strlen($source) > self::MAX_ADDRESS || strlen($target) > self::MAX_ADDRESS
                || preg_match('/[\x00-\x20\x7f]/', $source . $target) === 1
            ) {
                $this->refuse('unknown_error', 'The source and the target must be two different addresses, each of at most ' . self::MAX_ADDRESS . ' characters.');
            }

            \Idno\Core\Idno::site()->logging()->debug('received webmention from ' . self::line($source) . ' to ' . self::line($target));

            // Remove anchors from target URL, but save them to '#' input so we can still reference them later
            if (strpos($target, '#') !== false) {
                list($target, $fragment) = explode('#', $target, 2);
                if (!empty($fragment)) {
                    $this->setInput('#', $fragment);
                }
            }

            // The target must be an address of this site, and name a page that takes mentions
            $page = false;
            if (self::isOnThisSite($target)) {
                // If the target is a bare domain with no path, add /
                $route = $target;
                if (!parse_url($route, PHP_URL_PATH)) {
                    $route .= '/';
                }
                $page = \Idno\Core\Idno::site()->routes()->getRoute($route);
            }
            if (empty($page) || !$page->takesWebmentions()) {
                \Idno\Core\Idno::site()->logging()->error('Could not find handler for ' . self::line($target));
                $this->refuse('target_not_found', 'The target page ' . $target . ' does not exist.');
            }

            // A page can't webmention itself. Compare URL paths directly instead of creating
            // Page objects via getRoute(), which has side effects (overwrites currentPage,
            // triggers page/ready events, sends duplicate headers) that can break annotation processing.
            if (\Idno\Common\Entity::isLocalUUID($source)) {
                $source_path = parse_url($source, PHP_URL_PATH);
                $target_path = parse_url($target, PHP_URL_PATH);
                if ($source_path && $target_path && rtrim($source_path, '/') === rtrim($target_path, '/')) {
                    $this->refuse('target_not_supported', 'A page can\'t webmention itself.');
                }
            }

            // SSRF protection: validate source URL before fetching
            if (!\Idno\Core\UrlValidator::isSafeUrl($source)) {
                $this->refuse('source_not_allowed', 'The source URL is not allowed.');
            }

            \Idno\Core\Idno::site()->logging()->debug('webmention is ok with target page ' . get_class($page));
            // safeSend() also checks every address the source redirects to
            if (!($source_response = \Idno\Core\Webservice::safeSend('get', $source))) {
                \Idno\Core\Idno::site()->logging()->warning('No content from ' . self::line($source));
                $this->refuse('source_not_found', 'The source content for ' . $source . ' could not be obtained.');
            }
            if (!substr_count($source_response['content'], $target) && $source_response['response'] != 410) {
                \Idno\Core\Idno::site()->logging()->warning('No link from ' . self::line($source) . ' to ' . self::line($target));
                $this->refuse('no_link_found', 'The source URI does not contain a link to the target URI.');
            }

            $source_mf2 = \Idno\Core\Webmention::parseContent($source_response['content'], $source);
            // Set source and target information as input variables
            $page->setPermalink();
            if (!$page->webmentionContent($source, $target, $source_response, $source_mf2)) {
                $this->refuse('source_not_supported', 'Could not interpret source as a comment.');
            }
            header('X-Content-Type-Options: nosniff');
            $this->setResponse(202); // Webmention received a-ok.
            exit;
        }

        /**
         * Whether an address is on this site's own host: http or https, no user information, and
         * the site's host exactly, whatever the case (not a host that only begins or ends like it).
         * A port written in the address must be the site's.
         */
        protected static function isOnThisSite(string $address): bool
        {
            $site   = parse_url((string)\Idno\Core\Idno::site()->config()->getURL());
            $parts  = parse_url($address);
            $normal = function ($host) {
                return rtrim(strtolower((string)$host), '.');
            };
            if (!is_array($site) || !is_array($parts) || empty($site['host']) || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass'])
                || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || $normal($parts['host']) !== $normal($site['host'])
            ) {
                return false;
            }
            if (isset($parts['port'])) {
                $default = strtolower($site['scheme'] ?? 'http') === 'https' ? 443 : 80;

                return (int)$parts['port'] === (int)($site['port'] ?? $default);
            }

            return true;
        }

        /**
         * Answer a refusal and end the request: 400, as JSON. What the sender wrote is in the
         * text, so none of it can be markup, whatever shows the answer.
         */
        protected function refuse(string $error, string $text)
        {
            $this->setResponse(400); // Webmention failed.
            header('Content-Type: application/json');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['error' => $error, 'error_text' => $text], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            exit;
        }

        /**
         * What a sender supplied, for a log line: no control characters, and no more than 200 bytes
         */
        protected static function line(string $text): string
        {
            return substr((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text), 0, 200);
        }

    }

}
