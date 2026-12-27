<?php

declare(strict_types=1);

namespace Idno\Templating;

/**
 * What a Twig template can ask of the running site, one method for each named function and filter of IdnoTwigExtension
 * that needs the site (Idno\Legacy\LegacyTemplateHelpers is over the legacy application). A method takes the plain values
 * the template gave it and answers a plain value: there is no way to reach a service or a class by name through it.
 *
 * Methods that answer markup (`formToken`, `actionLink`, `pagination`, the four text filters and `sanitizeHtml`) answer HTML
 * the extension marks as safe, so each must escape or purify everything in it that a person or another site supplied.
 */
interface TemplateHelpers
{
    // site

    /**
     * The site's address followed by $path (`siteUrl('tag/photos')` is `https://example.com/tag/photos`), as the site shows it to visitors.
     */
    public function siteUrl(string $path = ''): string;

    /**
     * The address of a page as `Page::currentUrl()` builds it: the scheme, user, host and port of the site's configured address
     * and then the request URI (path and query, as the server gave it). Never the request's own Host header or scheme.
     */
    public function currentUrlFor(string $requestUri): string;

    /**
     * The parts of the address of a page, as `Page::currentUrl(true)` gives them: what `parse_url()` reads from the site's
     * configured address, with the request URI (path and query, as the server gave it) as `path`. Never the request's own Host header.
     *
     * @return array<string, mixed> The `parse_url()` parts (`scheme`, `host`, `port` and so on) of the site's address, with `path` set to the request URI
     */
    public function currentUrlPartsFor(string $requestUri): array;

    /**
     * The address of the host that serves the site's static files, followed by $path. It is the site's own address when no static host is set.
     */
    public function staticUrl(string $path = ''): string;

    /**
     * The site's title, as plain text.
     */
    public function siteTitle(): string;

    /**
     * The icons the site offers for browsers and devices, by kind.
     *
     * @return array<string, mixed> The icons, keyed by kind
     */
    public function siteIcons(): array;

    /**
     * The value of a setting a template may read, null for any other (the settings that describe the server, secrets, an unknown name): an
     * allow-list that core's and the bundled plugins' templates name, and a plugin extends for its own settings with allowSettings(). The
     * extension also refuses the settings that are secrets before it asks.
     */
    public function setting(string $name): mixed;

    /**
     * The `map_tile_url` setting as it is stored, not redacted (a tile address may carry its provider's key in the query: it is public, every viewer's browser
     * sends it); null when it is not set. `IdnoTwigExtension::mapTileUrl()` decides what may be drawn from it.
     */
    public function mapTileSetting(): ?string;

    /**
     * Lets templates read the named settings of a plugin (a plugin's `Main` calls it with its own setting names). A name the redactor calls a
     * secret, or that is not a plain name, is an \InvalidArgumentException.
     */
    public function allowSettings(string ...$names): void;

    /**
     * Whether the signed-in member may publish on this site. False for a visitor.
     */
    public function canWrite(): bool;

    /**
     * Whether the site accepts new members. A plugin can say no through the `users/add/check` event.
     */
    public function canAddUsers(): bool;

    /**
     * Whether the administrator may make the site private (the `site/walledgarden/check` event decides, as `Config::canMakeSitePrivate()` does).
     */
    public function canMakeSitePrivate(): bool;

    /**
     * Whether the admin menu lists the page of the tables an upgrade from Idno 1.x left (no statement unless a signed-in
     * administrator is viewing).
     */
    public function legacyTablesInMenu(): bool;

    /**
     * The content types registered with the site.
     *
     * @return list<object> The registered content types, in registration order
     */
    public function contentTypes(): array;

    /**
     * The content type registered for an IndieWeb post type name (`note`, `article`, `photo`), or null when none is.
     */
    public function contentTypeForPostType(string $type): ?object;

    // viewer

    /**
     * The signed-in member, or null for a visitor.
     */
    public function currentUser(): ?object;

    /**
     * Whether the viewer is signed in.
     */
    public function isLoggedIn(): bool;

    /**
     * Whether the viewer is signed in as an administrator.
     */
    public function isAdmin(): bool;

    // page

    /**
     * What the page was asked for under the name (a query or form value), or $default when there is none or no page is being served.
     */
    public function input(string $name, mixed $default = null): mixed;

    /**
     * Whether the page being served is at $path. False when no page is being served.
     */
    public function pathMatches(string $path): bool;

    /**
     * Whether the page being served is the permalink of a post or a member. False when no page is being served.
     */
    public function isPermalink(): bool;

    /**
     * The key of the item of the side navigation that is the page being served (`NavigationItem`): `home`, `profile`, `search`, `drafts`,
     * `settings`, `admin` or `login`; an empty string when the page is none of them or no page is being served.
     */
    public function currentNavigationItem(): string;

    /**
     * Whether the page being served is the permalink of this very entity (a permalink page with no entity counts as the permalink of whatever
     * is drawn on it). The profile is the permalink of a member and draws the member's posts as a list: a post in that list is not on its own
     * page, so its templates ask this and not isPermalink(). False when there is no page.
     */
    public function isPermalinkFor(mixed $entity): bool;

    /**
     * Whether a page is being served and it is not a permalink page: a stream, a listing, an admin page. False when there is no page (a console
     * process, the queue worker that draws an export's entities), which is not the same as "not a permalink".
     */
    public function isStreamPage(): bool;

    /**
     * Whether the page was asked for by script from another page, so that only a fragment is wanted and not the whole shell.
     */
    public function isXhr(): bool;

    /**
     * Whether the request was made over HTTPS: the answer of `Page::isSSL()` itself (the server's own word, the port, a proxy's
     * `X-Forwarded-Proto`; a console process has none, and is secure when the site's configured address is https), which the adapter
     * calls and does not copy.
     */
    public function isSecure(): bool;

    /**
     * The icon of the current page (`Page::getIcon()`: the owner's picture or the site's, as plugins may change it); empty
     * without a page.
     */
    public function pageIcon(): string;

    /**
     * The `user` variable the site's own template object holds, when `$template` IS that object, else null. Code that looks up an icon
     * (`Page::getIcon()`, `Entity::getIcon()`) draws a default avatar on the site's template object, which leaves the avatar's user there as
     * its `user` variable, and the page shell has always drawn what follows its icons (the identity links, the ActivityPub link, the structured
     * data) with whatever user the LAST such lookup left: the shell passes it on, because a Twig template sees no variable that another
     * template set on the object. A shell drawn on a copy of the site's template (not the object icon lookups write to) saw none of it.
     */
    public function siteTemplateUser(object $template): ?object;

    /**
     * The scripts or styles the page asked for, by the kind of asset in $type. An empty array when there is no page or none were asked for.
     *
     * @return array<string, string> The assets the page asked for, as the page keeps them; empty when none
     */
    public function pageAssets(string $type): array;

    /**
     * The member the page being served belongs to (a profile's member, a post's author), or null.
     */
    public function pageOwner(): ?object;

    /** The entity the current page is the permalink of (a post, a member), null for any other page and with no page. */
    public function pageEntity(): ?object;

    /**
     * The status the page answers with: 200 when no page is being served.
     */
    public function httpStatus(): int;

    /**
     * The address of the sign-in page, set to send the visitor on to $path afterwards.
     */
    public function loginUrlFor(string $path): string;

    /**
     * $url (the current page's address when empty) with the query value $name set to $value.
     */
    public function urlWithVar(string $name, string $value, string $url = ''): string;

    /**
     * $url without the query value $name.
     */
    public function urlWithoutVar(string $url, string $name): string;

    /**
     * The current page's address without the query value $name.
     */
    public function currentUrlWithoutVar(string $name): string;

    /**
     * The CSS classes for the page's `body` element, as one string. Empty when no page is being served.
     */
    public function bodyClasses(): string;

    // forms

    /**
     * The hidden fields a form carries so that the site accepts its submission, signed for $action (the address the form posts to).
     */
    public function formToken(string $action): string;

    /**
     * A link that sends a request to $url when followed, with the form token the site needs for it.
     *
     * @param array<string, mixed> $data    Extra values sent with the request
     * @param array<string, mixed> $options class, confirm, confirm-text, title, method
     */
    public function actionLink(string $url, string $label, array $data = [], array $options = []): string;

    /**
     * Hands markup that belongs after the page's content to the page shell, which prints it there, and returns an empty string. In a
     * request made by script there is no shell, so the markup is returned for the caller to print in place. With no page at all it is dropped.
     */
    public function formData(string $html): string;

    /**
     * The next number of the counter that makes the id of a form control unique on the page (the site has one, whichever template
     * draws the control).
     */
    public function nextInputId(): int;

    /**
     * What a form that takes files states and checks, as plain values the template escapes: the server's two limits in bytes and in
     * words (`max_file`, `max_total`, `file_size`, `total_size`), the sentence that states them (`text`; '' when there is no limit),
     * and the kinds of picture it takes (`image_kinds`, `image_accept`).
     *
     * @return array{max_file: int, max_total: int, file_size: string, total_size: string, text: string, image_kinds: list<string>, image_accept: string} The limits and the
     *         words that state them, as described above
     */
    public function uploadLimits(bool $several = false): array;

    /**
     * The token a form carries for an action at a time.
     */
    public function securityToken(string $action, string $time): string;

    /**
     * @return array<string, string> identifier => label for each time zone PHP lists, as of now
     */
    public function timezoneOptions(): array;

    /**
     * The offset from GMT of a time zone, how it is written, and how far it is from the signed-in member's own zone.
     *
     * @return array{offset: int, gmt: string, diff: ?string} `diff` is null for a visitor who is not logged in
     */
    public function timezoneInfo(string $zone): array;

    /**
     * Whether the address is on the site's list of blocked email addresses, which may not register.
     */
    public function emailIsBlocked(string $email): bool;

    // drawing

    /**
     * What the page shell needs, computed from the given variables (the template object's own are untouched).
     *
     * @param array<string, mixed> $vars The variables of the page being drawn
     * @return array<string, mixed> The variables the shell is drawn with
     */
    public function shellVariables(array $vars): array;

    /**
     * The page links for a list of $count items, $perPage to a page.
     *
     * @param array<string, mixed> $vars Only `control-id` and `source-url` are used; the rest is ignored
     */
    public function pagination(int $count, ?int $perPage = null, array $vars = []): string;

    /**
     * The syndication services available for a content type.
     *
     * @return list<string> The service names; empty when none apply
     */
    public function syndicationServices(string $contentType): array;

    /**
     * What the service says about whether it is chosen by default on the compose form, answered by listeners of the `syndication/selected/<service>` event.
     */
    public function syndicationSelected(string $service, ?string $username = null): mixed;

    /**
     * The kinds of thing the share form offers, after plugins have added or removed some. $types is returned when no plugin answers.
     *
     * @param array<string, string> $types The kinds the form offers by default
     * @return array<string, string> The kinds to offer, after plugins have changed them
     */
    public function shareTypes(array $types): array;

    /**
     * The text with shortened addresses written out in full, as plugins that know the shortener do (the `url/expandintext` event).
     */
    public function expandUrls(?object $object, string $text): string;

    /**
     * What a visitor may be told of an exception (`ExceptionMessage::forVisitor()`).
     */
    public function visitorMessage(\Throwable $exception): string;

    /**
     * Whether the viewer has the syndication service enabled (the service's own checker answers).
     */
    public function syndicationHas(string $service): bool;

    /**
     * The accounts the service has registered, each at least `username` and `name`; empty for a service with none.
     *
     * @return list<array<string, mixed>> One entry for each account
     */
    public function syndicationAccounts(string $service): array;

    /**
     * The address as it is on the site's attachment host (`Config::sanitizeAttachmentURL()`): unchanged when the site names none.
     */
    public function attachmentUrl(string $url): string;

    // lookups

    /**
     * The post or member this site's address names, or null when the address is not one of this site's records.
     */
    public function localEntity(string $url): ?object;

    /**
     * The stored file this site's address names, or null.
     */
    public function localFile(string $url): ?object;

    /**
     * The access groups the member with this record id owns, as a list. Empty when there are none.
     *
     * @return list<object> The member's access groups
     */
    public function accessGroupsOf(string $ownerId): array;

    /**
     * The member's most recent post, or null when they have published none.
     */
    public function latestPostOf(object $user): ?object;

    // text and addresses

    /**
     * The HTML with everything unsafe removed, ready to print as markup. Use it on text a member typed.
     */
    public function sanitizeHtml(string $html): string;

    /**
     * The text with paragraph tags added where it has blank lines. Plugins may format it first (the `text/format` event).
     */
    public function autop(string $html): string;

    /**
     * The HTML with each plain address in its text turned into a link.
     *
     * @param string $attributes HTML attribute text a template wrote itself (`rel="nofollow"`), put in the tag of each link: never from a person
     */
    public function parseUrls(string $html, string $attributes = ''): string;

    /**
     * The HTML with each `#hashtag` in its text linked to the site's tag page.
     */
    public function parseHashtags(string $html): string;

    /**
     * The HTML with each `@handle` in its text linked to that person.
     *
     * @param string|list<string>|null $inReplyTo The address or addresses the post replies to, which decide where a handle is linked; null when it is no reply
     */
    public function parseUsers(string $html, string|array|null $inReplyTo = null): string;

    /**
     * The address as it is shown to people: the site's own addresses lose their scheme (`example.com/note` and not `https://example.com/note`), and other addresses are returned as they are.
     */
    public function displayUrl(string $url): string;

    /**
     * The address with `http://` put in front when it has no scheme the site knows (`https:`, `mailto:`, `tel:` and a few others), so it can be used in a link.
     */
    public function fixUrl(string $url): string;

    /**
     * The address to load a picture from. At present that is the address it was given, whether the picture is the site's own or another site's.
     */
    public function proxiedImage(string $url, ?int $max = null, ?string $transform = null): string;

    /**
     * A plain-text excerpt of at most $words words.
     */
    public function sampleText(string $text, int $words = 32): string;
}
