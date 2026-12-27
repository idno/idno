<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;

/**
 * The rules for the app (the client) a member authorises, and for the address a sign-in is approved for. A sign-in code or an access token is sent to
 * the app's return address, so that address must be one the app itself owns: the approval page, the page that shows it and the member's own form for
 * adding an app all ask here.
 */
final class Clients
{
    /**
     * Takes the translation for the reasons it gives; without one the reasons are in English.
     */
    public function __construct(private readonly ?TemplateTranslation $translation = null)
    {
    }

    /**
     * What is wrong with an app's addresses, or null when they are acceptable. Both are required, both must be plain http or https addresses, and the
     * return address must have the client's scheme, host and port (a missing port is the scheme's own: 80 for http, 443 for https).
     * See https://indieauth.spec.indieweb.org/#redirect-url
     */
    public function refusal(?string $clientId, ?string $redirectUri): ?string
    {
        if (!$this->isWebAddress($clientId)) {
            return $this->say('client_id must be an http or https address.');
        }
        if (!$this->isWebAddress($redirectUri)) {
            return $this->say('redirect_uri must be an http or https address.');
        }
        if ($this->origin((string) $redirectUri) !== $this->origin((string) $clientId)) {
            return $this->say('redirect_uri must be on the same domain as client_id.');
        }

        return null;
    }

    /**
     * Whether the "me" of an approval is one the signed-in member may approve: their own address, or the address of the site (which is what a client
     * sends when the member typed the site's name). No "me" at all is fine too. The code is always issued for the member's own address, so this only
     * refuses a "me" that names somebody else.
     */
    public function isAddressOfMember(?string $me, string $memberAddress, string $siteAddress): bool
    {
        if ($me === null || $me === '') {
            return true;
        }
        $given = $this->comparableAddress($me);
        if ($given === null) {
            return false;
        }

        return $given === $this->comparableAddress($memberAddress) || $given === $this->comparableAddress($siteAddress);
    }

    /**
     * Whether an address is a plain http or https address: a scheme, a host, and nothing that programs are known to read differently. An address with a
     * backslash, whitespace or a control character, with a user or password part, or with a fragment is refused, because a browser and PHP can disagree
     * about which host such an address names.
     */
    private function isWebAddress(?string $address): bool
    {
        if ($address === null || preg_match('/[\x00-\x20\x7f\\\\#]/', $address)) {
            return false;
        }
        $parts = parse_url($address);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        // No user or password part: neither as PHP reads the address, nor an @ anywhere before the path begins
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $authority = substr($address, (int) strpos($address, '://') + 3);
        $authority = substr($authority, 0, strcspn($authority, '/?'));

        return !str_contains($authority, '@');
    }

    /**
     * The scheme, host and port an address is served from, as "scheme://host:port".
     */
    private function origin(string $address): string
    {
        $parts = parse_url($address);
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * An address in the form two addresses are compared in: host in lower case, the port when one is given, and the path without a slash at its end. The
     * scheme is left out, because a site can be reached over both http and https.
     *
     * @return string|null null for anything that is not an http or https address
     */
    private function comparableAddress(string $address): ?string
    {
        if (!$this->isWebAddress($address)) {
            return null;
        }
        $parts = parse_url($address);
        $comparable = strtolower($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $comparable .= ':' . $parts['port'];
        }
        $comparable .= rtrim($parts['path'] ?? '', '/');
        if (isset($parts['query'])) {
            $comparable .= '?' . $parts['query'];
        }

        return $comparable;
    }

    /**
     * A reason is drawn on a page for the member (never sent to an app), so it is in the page's language.
     */
    private function say(#[TranslatedText] string $text): string
    {
        return $this->translation?->translate($text) ?? $text;
    }
}
