<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\TemplateHelpers;

/**
 * A TemplateHelpers with no site behind it: each method answers something recognisable from its arguments and records the
 * call, so a test sees what the extension passed on. `parseUrls()` and the other text methods return their input unchanged in
 * a marker, to show that the extension (and not the double) escaped the text before.
 */
final class TemplateHelpersDouble implements TemplateHelpers
{
    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];

    public array $settings = ['title' => 'My site', 'smtp_password' => 'hunter2', 'dbpass' => 'x', 'dbuser' => 'root'];

    public bool $xhr = false;

    private int $inputIds = 0;

    public bool $secure = false;

    public ?object $iconUser = null;

    /** Records the call (the method and its arguments) for the test to read. */
    private function note(string $method, mixed ...$args): void
    {
        $this->calls[] = [$method, $args];
    }

    /** Answers a made-up address on `site.example` for the path, and records the call. */
    public function siteUrl(string $path = ''): string
    {
        $this->note(__FUNCTION__, $path);

        return 'https://site.example/' . $path;
    }

    /** Answers the request URI on `https://site.example`, and records the call. */
    public function currentUrlFor(string $requestUri): string
    {
        $this->note(__FUNCTION__, $requestUri);

        return 'https://site.example' . $requestUri;
    }

    /** Answers the URL parts of a made-up `https://site.example` address for the request URI, and records the call. */
    public function currentUrlPartsFor(string $requestUri): array
    {
        $this->note(__FUNCTION__, $requestUri);

        return ['scheme' => 'https', 'host' => 'site.example', 'path' => $requestUri];
    }

    /** Whether the double is set to be secure (`$secure`). */
    public function isSecure(): bool
    {
        return $this->secure;
    }

    /** A made-up page icon address. */
    public function pageIcon(): string
    {
        return 'https://static.example/page.png';
    }

    /** The user the double was given for the icon (`$iconUser`), or null. */
    public function siteTemplateUser(object $template): ?object
    {
        return $this->iconUser;
    }

    /** Answers a made-up address on `static.example` for the path, and records the call. */
    public function staticUrl(string $path = ''): string
    {
        $this->note(__FUNCTION__, $path);

        return 'https://static.example/' . $path;
    }

    /** A title with markup in it, so that a test can see whether the caller escaped it. */
    public function siteTitle(): string
    {
        return 'A <b>site</b>';
    }

    /** A made-up list of the site's icons with one default. */
    public function siteIcons(): array
    {
        return ['defaults' => ['default_57' => 'a.png']];
    }

    /** The value of the named setting in `$settings` (null when it is not there), and records the call. */
    public function setting(string $name): mixed
    {
        $this->note(__FUNCTION__, $name);

        return $this->settings[$name] ?? null;
    }

    public ?string $mapTile = null;

    /** The map tile setting the double was given (`$mapTile`). */
    public function mapTileSetting(): ?string
    {
        return $this->mapTile;
    }

    /** Records the setting names that were allowed. */
    public function allowSettings(string ...$names): void
    {
        $this->note(__FUNCTION__, ...$names);
    }

    /** Always true: the viewer may write. */
    public function canWrite(): bool
    {
        return true;
    }

    /** Always true: the viewer may add users. */
    public function canAddUsers(): bool
    {
        return true;
    }

    /** Always true: the viewer may make the site private. */
    public function canMakeSitePrivate(): bool
    {
        return true;
    }

    /** Always false: no legacy tables are in the menu. */
    public function legacyTablesInMenu(): bool
    {
        return false;
    }

    /** One content type, named `note`. */
    public function contentTypes(): array
    {
        return [(object) ['name' => 'note']];
    }

    /** The `note` content type for the type `note`, null for any other. */
    public function contentTypeForPostType(string $type): ?object
    {
        return $type === 'note' ? (object) ['name' => 'note'] : null;
    }

    /** A made-up current user with the handle `ben`. */
    public function currentUser(): ?object
    {
        return (object) ['handle' => 'ben'];
    }

    /** Always true. */
    public function isLoggedIn(): bool
    {
        return true;
    }

    /** Always false. */
    public function isAdmin(): bool
    {
        return false;
    }

    /** `20` for the `offset` input and the default for any other. */
    public function input(string $name, mixed $default = null): mixed
    {
        return $name === 'offset' ? '20' : $default;
    }

    /** True only for the path `a/b`. */
    public function pathMatches(string $path): bool
    {
        return $path === 'a/b';
    }

    /** An empty navigation item. */
    public function currentNavigationItem(): string
    {
        return '';
    }

    /** Always false. */
    public function isPermalinkFor(mixed $entity): bool
    {
        return false;
    }

    /** Always false. */
    public function isPermalink(): bool
    {
        return false;
    }

    public bool $streamPage = false;

    /** Whether the double is set to be a stream page (`$streamPage`). */
    public function isStreamPage(): bool
    {
        return $this->streamPage;
    }

    /** Whether the double is set to be an XHR request (`$xhr`). */
    public function isXhr(): bool
    {
        return $this->xhr;
    }

    /** One style sheet for the type `css`, nothing for any other type. */
    public function pageAssets(string $type): array
    {
        return $type === 'css' ? ['a' => '/a.css'] : [];
    }

    /** No page owner. */
    public function pageOwner(): ?object
    {
        return null;
    }

    /** No page entity. */
    public function pageEntity(): ?object
    {
        return null;
    }

    /** Always 200. */
    public function httpStatus(): int
    {
        return 200;
    }

    /** A made-up login address that forwards to the path. */
    public function loginUrlFor(string $path): string
    {
        return 'https://site.example/session/login/?fwd=' . rawurlencode($path);
    }

    /** The URL (a made-up one when empty) with the variable added as a query string. */
    public function urlWithVar(string $name, string $value, string $url = ''): string
    {
        return ($url === '' ? 'https://site.example/here' : $url) . '?' . $name . '=' . $value;
    }

    /** The URL with a marker naming the variable added to show it was asked to be removed. */
    public function urlWithoutVar(string $url, string $name): string
    {
        return $url . '#without-' . $name;
    }

    /** A made-up current address with a marker naming the variable added to show it was asked to be removed. */
    public function currentUrlWithoutVar(string $name): string
    {
        return 'https://site.example/here#without-' . $name;
    }

    /** Body classes with a quote and markup in them, so that a test can see whether the caller escaped them. */
    public function bodyClasses(): string
    {
        return 'page-a "quoted" <i>';
    }

    /** A hidden form token input whose value names the action, and records the call. */
    public function formToken(string $action): string
    {
        $this->note(__FUNCTION__, $action);

        return '<input name="__bTk" value="token-for-' . htmlspecialchars($action) . '">';
    }

    /** A plain link to the URL with the label, and records the call. */
    public function actionLink(string $url, string $label, array $data = [], array $options = []): string
    {
        $this->note(__FUNCTION__, $url, $label, $data, $options);

        return '<a href="' . $url . '">' . $label . '</a>';
    }

    /** The HTML itself for an XHR request and an empty string otherwise, and records the call. */
    public function formData(string $html): string
    {
        $this->note(__FUNCTION__, $html);

        return $this->xhr ? $html : '';
    }

    /** Made-up upload limits (2 MB a file, 8 MB in all) whose text says `several` or `one`, and records the call. */
    public function uploadLimits(bool $several = false): array
    {
        $this->note(__FUNCTION__);

        return ['max_file' => 2097152, 'max_total' => 8388608, 'file_size' => '2 MB', 'total_size' => '8 MB', 'text' => $several ? 'several' : 'one', 'image_kinds' => ['JPEG', 'PNG'], 'image_accept' => 'image/jpeg,image/png'];
    }

    /** The next input id, counting from 1, and records the call. */
    public function nextInputId(): int
    {
        $this->note(__FUNCTION__);

        return ++$this->inputIds;
    }

    /** A made-up token made of the action and the time, and records the call. */
    public function securityToken(string $action, string $time): string
    {
        $this->note(__FUNCTION__, $action, $time);

        return 'token-' . $action . '-' . $time;
    }

    /** Two time zones, UTC and London, and records the call. */
    public function timezoneOptions(): array
    {
        $this->note(__FUNCTION__);

        return ['UTC' => '(GMT) UTC', 'Europe/London' => '(GMT) Europe, London'];
    }

    /** A fixed offset of one hour for any zone, and records the call. */
    public function timezoneInfo(string $zone): array
    {
        $this->note(__FUNCTION__, $zone);

        return ['offset' => 3600, 'gmt' => '+01:00', 'diff' => null];
    }

    /** True only for `blocked@example.com`, and records the call. */
    public function emailIsBlocked(string $email): bool
    {
        $this->note(__FUNCTION__, $email);

        return $email === 'blocked@example.com';
    }

    /** The variables with a language added, and records the call. */
    public function shellVariables(array $vars): array
    {
        $this->note(__FUNCTION__, $vars);

        return $vars + ['lang' => 'en'];
    }

    /** A `nav` holding the count, and records the call. */
    public function pagination(int $count, ?int $perPage = null, array $vars = []): string
    {
        $this->note(__FUNCTION__, $count, $perPage, $vars);

        return '<nav>' . $count . '</nav>';
    }

    /** The one service `twitter`, for any content type. */
    public function syndicationServices(string $contentType): array
    {
        return ['twitter'];
    }

    /** The service and the user name joined by a colon. */
    public function syndicationSelected(string $service, ?string $username = null): mixed
    {
        return $service . ':' . $username;
    }

    /** The types with an extra type added. */
    public function shareTypes(array $types): array
    {
        return $types + ['x' => 'X'];
    }

    /** The text with the word `expanded` added. */
    public function expandUrls(?object $object, string $text): string
    {
        return $text . ' expanded';
    }

    /** No entity for any address. */
    public function localEntity(string $url): ?object
    {
        return null;
    }

    /** No file for any address. */
    public function localFile(string $url): ?object
    {
        return null;
    }

    /** A fixed message for a TypeError and the exception's own message for any other, and records the call. */
    public function visitorMessage(\Throwable $exception): string
    {
        $this->note(__FUNCTION__, $exception->getMessage());

        return $exception instanceof \TypeError ? 'Something went wrong.' : $exception->getMessage();
    }

    /** Always true, and records the call. */
    public function syndicationHas(string $service): bool
    {
        $this->note(__FUNCTION__, $service);

        return true;
    }

    /** No accounts, and records the call. */
    public function syndicationAccounts(string $service): array
    {
        $this->note(__FUNCTION__, $service);

        return [];
    }

    /** The URL unchanged, and records the call. */
    public function attachmentUrl(string $url): string
    {
        $this->note(__FUNCTION__, $url);

        return $url;
    }

    /** No access groups. */
    public function accessGroupsOf(string $ownerId): array
    {
        return [];
    }

    /** No latest post. */
    public function latestPostOf(object $user): ?object
    {
        return null;
    }

    /** The HTML inside a `[sanitized ...]` marker, and records the call. */
    public function sanitizeHtml(string $html): string
    {
        $this->note(__FUNCTION__, $html);

        return '[sanitized ' . $html . ']';
    }

    /** The HTML in a paragraph, and records the call. */
    public function autop(string $html): string
    {
        $this->note(__FUNCTION__, $html);

        return '<p>' . $html . '</p>';
    }

    /** The HTML unchanged, and records the call. */
    public function parseUrls(string $html, string $attributes = ''): string
    {
        $this->note(__FUNCTION__, $html, $attributes);

        return $html;
    }

    /** The HTML unchanged, and records the call. */
    public function parseHashtags(string $html): string
    {
        $this->note(__FUNCTION__, $html);

        return $html;
    }

    /** The HTML unchanged, and records the call. */
    public function parseUsers(string $html, string|array|null $inReplyTo = null): string
    {
        $this->note(__FUNCTION__, $html, $inReplyTo);

        return $html;
    }

    /** The address without its scheme, as a protocol-relative address. */
    public function displayUrl(string $url): string
    {
        return '//' . preg_replace('~^https?://~', '', $url);
    }

    /** The URL, with `http://` put in front when it has no scheme. */
    public function fixUrl(string $url): string
    {
        return str_starts_with($url, 'http') ? $url : 'http://' . $url;
    }

    /** The URL unchanged, and records the call. */
    public function proxiedImage(string $url, ?int $max = null, ?string $transform = null): string
    {
        $this->note(__FUNCTION__, $url, $max, $transform);

        return $url;
    }

    /** The first `$words` words of the text, and records the call. */
    public function sampleText(string $text, int $words = 32): string
    {
        $this->note(__FUNCTION__, $text, $words);

        return implode(' ', array_slice(explode(' ', $text), 0, $words));
    }
}
