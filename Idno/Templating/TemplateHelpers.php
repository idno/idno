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
     * @return array<string, mixed>
     */
    public function currentUrlPartsFor(string $requestUri): array;

    public function staticUrl(string $path = ''): string;

    public function siteTitle(): string;

    /**
     * @return array<string, mixed>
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

    public function canWrite(): bool;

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
     * @return list<object>
     */
    public function contentTypes(): array;

    public function contentTypeForPostType(string $type): ?object;

    // viewer

    public function currentUser(): ?object;

    public function isLoggedIn(): bool;

    public function isAdmin(): bool;

    // page

    public function input(string $name, mixed $default = null): mixed;

    public function pathMatches(string $path): bool;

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
     * @return array<string, string>
     */
    public function pageAssets(string $type): array;

    public function pageOwner(): ?object;

    /** The entity the current page is the permalink of (a post, a member), null for any other page and with no page. */
    public function pageEntity(): ?object;

    public function httpStatus(): int;

    public function loginUrlFor(string $path): string;

    public function urlWithVar(string $name, string $value, string $url = ''): string;

    public function urlWithoutVar(string $url, string $name): string;

    public function currentUrlWithoutVar(string $name): string;

    public function bodyClasses(): string;

    // forms

    public function formToken(string $action): string;

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options class, confirm, confirm-text, title, method
     */
    public function actionLink(string $url, string $label, array $data = [], array $options = []): string;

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
     * @return array{max_file: int, max_total: int, file_size: string, total_size: string, text: string, image_kinds: list<string>, image_accept: string}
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
     * @return array{offset: int, gmt: string, diff: ?string} `diff` is null for a visitor who is not logged in
     */
    public function timezoneInfo(string $zone): array;

    public function emailIsBlocked(string $email): bool;

    // drawing

    /**
     * What the page shell needs, computed from the given variables (the template object's own are untouched).
     *
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    public function shellVariables(array $vars): array;

    /**
     * @param array<string, mixed> $vars
     */
    public function pagination(int $count, ?int $perPage = null, array $vars = []): string;

    /**
     * @return list<string>
     */
    public function syndicationServices(string $contentType): array;

    public function syndicationSelected(string $service, ?string $username = null): mixed;

    /**
     * @param array<string, string> $types
     * @return array<string, string>
     */
    public function shareTypes(array $types): array;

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
     * @return list<array<string, mixed>>
     */
    public function syndicationAccounts(string $service): array;

    /**
     * The address as it is on the site's attachment host (`Config::sanitizeAttachmentURL()`): unchanged when the site names none.
     */
    public function attachmentUrl(string $url): string;

    // lookups

    public function localEntity(string $url): ?object;

    public function localFile(string $url): ?object;

    /**
     * @return list<object>
     */
    public function accessGroupsOf(string $ownerId): array;

    public function latestPostOf(object $user): ?object;

    // text and addresses

    public function sanitizeHtml(string $html): string;

    public function autop(string $html): string;

    /**
     * @param string $attributes HTML attribute text a template wrote itself (`rel="nofollow"`), put in the tag of each link: never from a person
     */
    public function parseUrls(string $html, string $attributes = ''): string;

    public function parseHashtags(string $html): string;

    /**
     * @param string|list<string>|null $inReplyTo
     */
    public function parseUsers(string $html, string|array|null $inReplyTo = null): string;

    public function displayUrl(string $url): string;

    public function fixUrl(string $url): string;

    public function proxiedImage(string $url, ?int $max = null, ?string $transform = null): string;

    public function sampleText(string $text, int $words = 32): string;
}
