<?php

declare(strict_types=1);

namespace IdnoPlugins\Webhooks\Service;

use Idno\Core\UrlValidator;

/**
 * What the administrator's form sends, as the list of hooks that is stored.
 */
final class WebhookList
{
    /**
     * The hooks the form sent: each row with an address that is a web address (`http` or `https`) becomes a hook with the title the row gave, or the
     * address's host when it gave none. A blank row, and a row that is not text, is left out silently; any other row is refused, and its text is returned so the page can say so.
     *
     * @return array{hooks: list<array{url: string, title: string}>, refused: list<string>}
     */
    public static function fromForm(mixed $addresses, mixed $titles): array
    {
        $hooks = [];
        $refused = [];
        if (!is_array($addresses)) {
            return ['hooks' => $hooks, 'refused' => $refused];
        }
        $titles = is_array($titles) ? $titles : [];
        foreach ($addresses as $key => $address) {
            $address = is_string($address) ? trim($address) : '';
            if ($address === '') {
                continue;
            }
            $url = UrlValidator::httpUrl($address);
            // httpUrl() also takes "//host/path", which has no scheme to post to
            if ($url === '' || !preg_match('~^https?://~i', $url)) {
                $refused[] = $address;
                continue;
            }
            $title = $titles[$key] ?? '';
            $title = is_string($title) && $title !== '' ? $title : (string) parse_url($url, PHP_URL_HOST);
            $hooks[] = ['url' => $url, 'title' => $title];
        }

        return ['hooks' => $hooks, 'refused' => $refused];
    }
}
