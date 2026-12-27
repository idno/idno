<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Core\Webservice;
use Idno\Entities\AccessGroup;
use Idno\Entities\File;
use Idno\Portability\SettingsRedactor;
use Idno\Templating\NavigationItem;
use Idno\Templating\TemplateHelpers;

/**
 * What Twig templates ask of the site, over the legacy application (`Idno::site()`). Nothing here needs the application until a
 * method is called, so the object can be built, and the Twig environment with it, where the legacy application is not booted
 * (`debug:twig`, with the schema gate closed).
 *
 * Where a legacy method this wraps would hand markup to a template that is marked safe, what in the markup came from a member
 * or a remote site is escaped or neutralised here (`actionLink()`, `pagination()`): the notes on those methods. (The text linkers
 * are safe in the legacy methods themselves, which the `.tpl.php` templates also call.)
 *
 * `setting()` is an ALLOW-LIST: a template reads only the settings in TEMPLATE_SETTINGS (every name core's and the bundled plugins'
 * Twig templates read, and a plugin adds the names of its own settings with allowSettings()). Any other name is null, whatever
 * the setting holds: the stored settings also hold facts about the server (the database, the upload directory, who is told of an
 * error) and secrets, which a template of a third-party plugin or theme must not be able to print.
 */
final class LegacyTemplateHelpers implements TemplateHelpers
{
    /**
     * The settings a template may read, in groups with the reason each group is there. A name the redactor calls a secret is never
     * listed (`LegacyTemplateHelpersTest` checks this and that every name the bundled templates read is here).
     */
    public const TEMPLATE_SETTINGS = [
        'the site\'s name, address and look, drawn in the page shell and the mails' => ['title', 'description', 'homepagetitle', 'url', 'items_per_page', 'user_avatar_favicons', 'assets'],
        'who may register, post and see the site' => ['open_registration', 'walled_garden', 'single_user', 'show_privacy', 'blocked_emails'],
        'what the site says to the IndieWeb and when it shares' => ['hub', 'indieweb_citation', 'indieweb_reference', 'share_backup_url'],
        'the attribution a check-in\'s map shows when the administrator chose another tile source' => ['map_attribution'],
        'what the administration pages show and edit' => ['alwaysplugins', 'debug', 'from_email', 'smtp_host', 'smtp_port', 'smtp_secure'],
    ];

    /** @var array<string, true> the names a plugin allowed for its own settings, for this helper */
    private array $pluginSettings = [];

    /** Whether the admin menu lists the legacy tables, decided once per request (null: not decided yet). */
    private ?bool $legacyTablesInMenu = null;

    /**
     * Lets the templates of a plugin read the settings of its own, by name. Throws an `\InvalidArgumentException` for a name that is not 1 to 128 letters, digits,
     * underscores, dots and hyphens, or that is a secret by its name (a password, a key, a token).
     */
    public function allowSettings(string ...$names): void
    {
        foreach ($names as $name) {
            if ($name === '' || preg_match('/\A[A-Za-z0-9_.\-]{1,128}\z/', $name) !== 1) {
                throw new \InvalidArgumentException('A template setting name is 1 to 128 letters, digits, underscores, dots and hyphens');
            }
            if (SettingsRedactor::redact([$name => 'x'], null) === []) {
                throw new \InvalidArgumentException('The setting ' . $name . ' is a secret by its name: a template cannot read it');
            }
        }
        foreach ($names as $name) {
            $this->pluginSettings[$name] = true;
        }
    }

    /**
     * Whether a template may read this setting: it is in TEMPLATE_SETTINGS or a plugin allowed it.
     */
    private function settingAllowed(string $name): bool
    {
        if (isset($this->pluginSettings[$name])) {
            return true;
        }
        foreach (self::TEMPLATE_SETTINGS as $group) {
            if (in_array($name, $group, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The site's address followed by `$path`, as the site shows it to visitors.
     */
    public function siteUrl(string $path = ''): string
    {
        return Idno::site()->config()->getDisplayURL() . $path;
    }

    /**
     * The address of a page: the scheme, user, host and port of the site's configured address, then the request URI. Never the request's own Host header.
     */
    public function currentUrlFor(string $requestUri): string
    {
        $url = parse_url((string) Idno::site()->config()->url);
        $url = is_array($url) ? $url : [];
        $url['path'] = $requestUri;

        return \Idno\Common\Page::buildUrl($url);
    }

    /**
     * The parts of that address as `parse_url()` gives them, with the request URI as `path`.
     */
    public function currentUrlPartsFor(string $requestUri): array
    {
        $url = parse_url((string) Idno::site()->config()->url);
        $url = is_array($url) ? $url : [];
        $url['path'] = $requestUri;

        return $url;
    }

    /**
     * The address of the host that serves the site's static files, followed by `$path`.
     */
    public function staticUrl(string $path = ''): string
    {
        return Idno::site()->config()->getStaticURL() . $path;
    }

    /**
     * The site's title, as plain text.
     */
    public function siteTitle(): string
    {
        return (string) Idno::site()->config()->getTitle();
    }

    /**
     * The icons the site offers for browsers and devices, by kind.
     */
    public function siteIcons(): array
    {
        return Idno::site()->getSiteIcons();
    }

    /**
     * The value of a setting a template may read, or null when it is not set or not allowed. The `hub` is the address the site advertises, not the stored one.
     */
    public function setting(string $name): mixed
    {
        if (!$this->settingAllowed($name)) {
            return null;
        }
        // What the site uses, which is not always what is stored: a hub that is no plain address is not advertised
        if ($name === 'hub') {
            return Idno::site()->config()->getHub();
        }
        $settings = Idno::site()->config()->config;

        return is_array($settings) ? ($settings[$name] ?? null) : null;
    }

    /**
     * The `map_tile_url` setting as stored, or null when it is not set or not text.
     */
    public function mapTileSetting(): ?string
    {
        $settings = Idno::site()->config()->config;
        $value = is_array($settings) ? ($settings['map_tile_url'] ?? null) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * Whether the signed-in member may publish on this site.
     */
    public function canWrite(): bool
    {
        return (bool) Idno::site()->canWrite();
    }

    /**
     * Whether the site accepts new members.
     */
    public function canAddUsers(): bool
    {
        return (bool) Idno::site()->config()->canAddUsers();
    }

    /**
     * Whether the administrator may make the site private.
     */
    public function canMakeSitePrivate(): bool
    {
        return (bool) Idno::site()->config()->canMakeSitePrivate();
    }

    /**
     * Whether the admin menu lists the page of what an upgrade from Idno 1.x left behind. Only a signed-in administrator is ever shown it, and that
     * costs no statement for anyone else; for an administrator it is `LegacyTables::worthShowing()` (no statement while legacy tables exist, else at
     * most one `limit 1` probe of the rejects), decided once per request. A failure is logged and means no entry: the menu must always draw.
     */
    public function legacyTablesInMenu(): bool
    {
        // Who is viewing is asked on every call: the memo is only the answer about the tables, never about the viewer
        $session = Idno::site()->session();
        if (!$session->isLoggedIn() || !$session->currentUser()->isAdmin()) {
            return false;
        }
        if ($this->legacyTablesInMenu !== null) {
            return $this->legacyTablesInMenu;
        }
        try {
            $this->legacyTablesInMenu = Idno::container()->get(\Idno\Upgrade\LegacyTables::class)->worthShowing();
        } catch (\Throwable $e) {
            Idno::site()->logging()->error('Could not tell whether there are legacy tables: ' . \Idno\Upgrade\LegacyDataCopier::clean(get_class($e) . ': ' . $e->getMessage()));
            $this->legacyTablesInMenu = false;
        }

        return $this->legacyTablesInMenu;
    }

    /**
     * The registered content types, as a list.
     */
    public function contentTypes(): array
    {
        return array_values(ContentType::getRegistered() ?: []);
    }

    /**
     * The content type registered for an IndieWeb post type name (`note`, `article`, `photo`), or null when none is.
     */
    public function contentTypeForPostType(string $type): ?object
    {
        return ContentType::getRegisteredForIndieWebPostType($type) ?: null;
    }

    /**
     * The signed-in member, or null for a visitor.
     */
    public function currentUser(): ?object
    {
        return Idno::site()->session()->currentUser() ?: null;
    }

    /**
     * Whether the viewer is signed in.
     */
    public function isLoggedIn(): bool
    {
        return (bool) Idno::site()->session()->isLoggedIn();
    }

    /**
     * Whether the viewer is signed in as an administrator.
     */
    public function isAdmin(): bool
    {
        return (bool) Idno::site()->session()->isAdmin();
    }

    /**
     * What the page was asked for under the name (a query or form value), or `$default` when there is none or no page is being served.
     */
    public function input(string $name, mixed $default = null): mixed
    {
        $page = Idno::site()->currentPage();

        return $page ? $page->getInput($name, $default) : $default;
    }

    /**
     * Whether the current page is at this path of the site (the path is relative to the site's address, and a trailing slash does not matter). Used to mark the active menu item.
     */
    public function pathMatches(string $path): bool
    {
        $page = Idno::site()->currentPage();

        return $page ? (bool) $page->doesPathMatch($path) : false;
    }

    /**
     * Whether the page being served is the permalink of a post or a member. False when no page is being served.
     */
    public function isPermalink(): bool
    {
        $page = Idno::site()->currentPage();

        return $page ? (bool) $page->isPermalink() : false;
    }

    /**
     * The item of the site's navigation the current page belongs to, so the menu can mark it. Empty when the page is not one a controller serves.
     */
    public function currentNavigationItem(): string
    {
        $page = Idno::site()->currentPage();
        if (!($page instanceof ControllerPage)) {
            return '';
        }
        $viewer = Idno::site()->session()->currentUser();
        $descriptor = $page->context()->page();

        return NavigationItem::of(
            $page->pageClassName(),
            $page->response(),
            is_string($q = $page->getInput('q')) ? $q : '',
            $page->context()->arguments(),
            $viewer ? (string) $viewer->getHandle() : null,
            $descriptor->accountPage,
            $descriptor->settingsPage
        );
    }

    /**
     * Whether the page being served is the permalink of this very entity. False when no page is being served.
     */
    public function isPermalinkFor(mixed $entity): bool
    {
        $page = Idno::site()->currentPage();

        return $page ? (bool) $page->isPermalinkFor($entity) : false;
    }

    /**
     * Whether a page is being served and it is not a permalink page.
     */
    public function isStreamPage(): bool
    {
        $page = Idno::site()->currentPage();

        return $page ? !$page->isPermalink() : false;
    }

    /**
     * Whether the current page is answering an XHR request.
     */
    public function isXhr(): bool
    {
        $page = Idno::site()->currentPage();

        return $page ? (bool) $page->xhr : false;
    }

    /**
     * Delegates to `Page::isSSL()` (the server's HTTPS variable, the port, `X-Forwarded-Proto`): the one rule the old templates asked,
     * not a second copy of it.
     */
    public function isSecure(): bool
    {
        return (bool) \Idno\Common\Page::isSSL();
    }

    /**
     * The icon of the page being served; empty when there is none.
     */
    public function pageIcon(): string
    {
        $page = Idno::site()->currentPage();

        return $page ? (string) $page->getIcon() : '';
    }

    /**
     * The `user` variable the site's own template object holds when `$template` is that object, else null.
     */
    public function siteTemplateUser(object $template): ?object
    {
        $site = Idno::site()->template();
        $user = $template === $site ? ($site->vars['user'] ?? null) : null;

        return is_object($user) ? $user : null;
    }

    /**
     * The scripts or styles the page asked for, for the kind of asset `$type`. Empty when there is no page or none were asked for.
     */
    public function pageAssets(string $type): array
    {
        $page = Idno::site()->currentPage();
        $assets = $page ? $page->getAssets($type) : false;

        return is_array($assets) ? $assets : [];
    }

    /**
     * The member the page being served belongs to (a profile's member, a post's author), or null.
     */
    public function pageOwner(): ?object
    {
        $page = Idno::site()->currentPage();

        return $page ? ($page->getOwner() ?: null) : null;
    }

    /**
     * The post the current page is the permalink of, or null on any other page.
     */
    public function pageEntity(): ?object
    {
        $page = Idno::site()->currentPage();

        return ($page && $page->isPermalink()) ? ($page->getEntity() ?: null) : null;
    }

    /**
     * The status the current page is answered with, 200 when there is no page.
     */
    public function httpStatus(): int
    {
        $page = Idno::site()->currentPage();

        return $page ? $page->response() : 200;
    }

    /**
     * The address of the sign-in page that sends the member on to `$path` afterwards.
     */
    public function loginUrlFor(string $path): string
    {
        $page = Idno::site()->currentPage();
        if ($page) {
            return (string) $page->forwardToLogin($path, true);
        }

        return Idno::site()->config()->getDisplayURL() . 'session/login/?fwd=' . Webservice::encodeValue($path);
    }

    /**
     * `$url` (the current page's address when empty) with the query value `$name` set to `$value`.
     */
    public function urlWithVar(string $name, string $value, string $url = ''): string
    {
        return (string) Idno::site()->template()->getURLWithVar($name, $value, $url);
    }

    /**
     * `$url` without the query value `$name`.
     */
    public function urlWithoutVar(string $url, string $name): string
    {
        return (string) Idno::site()->template()->getURLWithoutVar($url, $name);
    }

    /**
     * The current page's address without the query value `$name`.
     */
    public function currentUrlWithoutVar(string $name): string
    {
        return (string) Idno::site()->template()->getCurrentURLWithoutVar($name);
    }

    /**
     * Without a page (a console process) there are no classes to give.
     */
    public function bodyClasses(): string
    {
        return Idno::site()->currentPage() ? (string) Idno::site()->template()->getBodyClasses() : '';
    }

    /**
     * What `Actions::signForm()` draws: the token's hidden fields. The action is escaped by the token template.
     */
    public function formToken(string $action): string
    {
        return (string) Idno::site()->actions()->signForm($action);
    }

    /**
     * What `Actions::createLink()` draws. The `forms/link` template escapes the class, title and confirmation text itself (and
     * refuses an address that is neither http(s) nor relative to the site: `UrlValidator::linkUrl()`); this adds that the
     * confirmation text is one line, and that the address keeps what a URL holds and percent-encodes a character that could
     * end the attribute or start a tag (it is also what the token is signed for, so a page's own address, which has none of
     * them, is unchanged). Only the options the template reads are passed on (an option cannot replace the url or label). The
     * label is markup: the caller's.
     */
    public function actionLink(string $url, string $label, array $data = [], array $options = []): string
    {
        $options = array_intersect_key($options, array_flip(['class', 'confirm', 'confirm-text', 'title', 'method']));
        if (isset($options['confirm-text'])) {
            $options['confirm-text'] = str_replace(["\r", "\n"], ' ', (string) $options['confirm-text']);
        }
        $url = (string) preg_replace_callback('/["<>\x00-\x20\x7f]/', static fn (array $m): string => rawurlencode($m[0]), $url);

        return (string) Idno::site()->actions()->createLink($url, $label, $data, $options);
    }

    /**
     * In an XHR request the markup is returned to the template that is drawing the control (nothing draws the shell there);
     * otherwise it is registered with the shell's `shell/form-data` and nothing is returned. With no current page (a console process:
     * the queue worker's export draws entities with action links) nothing would ever draw or clear the registrations, so nothing is
     * registered and nothing is returned.
     */
    public function formData(string $html): string
    {
        $page = Idno::site()->currentPage();
        if (!$page) {
            return '';
        }
        if ($page->xhr) {
            return $html;
        }
        Idno::site()->template()->extendTemplateWithContent('shell/form-data', $html);

        return '';
    }

    /**
     * What a form that takes files states and checks: the server's limits in bytes and in words, the sentence that states them and the picture kinds it takes.
     */
    public function uploadLimits(bool $several = false): array
    {
        return \Idno\Core\Upload::limitsForForm($several);
    }

    /**
     * The next number of the counter that makes the id of a form control unique on the page.
     */
    public function nextInputId(): int
    {
        global $input_id;
        $input_id = (int) $input_id + 1;

        return $input_id;
    }

    /**
     * The session's form token (the action and the time are ignored).
     */
    public function securityToken(string $action, string $time): string
    {
        return (string) \Idno\Core\Bonita\Forms::token($action, $time);
    }

    /**
     * Every time zone as a list for a select: the name as the key, and a label such as `(GMT-05:00) America, New_York`.
     */
    public function timezoneOptions(): array
    {
        $options = [];
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        foreach (timezone_identifiers_list() as $timezone) {
            $now->setTimezone(new \DateTimeZone($timezone));
            $offset = $now->getOffset();
            $hours = intval($offset / 3600);
            $minutes = abs(intval($offset % 3600 / 60));
            $options[$timezone] = '(' . 'GMT' . ($offset ? sprintf('%+03d:%02d', $hours, $minutes) : '') . ') ' . str_replace('/', ', ', $timezone);
        }

        return $options;
    }

    /**
     * The offset of a time zone from GMT as a number and as text, and, for a signed-in member, how far it is from the member's own time zone (null for a visitor).
     */
    public function timezoneInfo(string $zone): array
    {
        $offset = \Idno\Core\Time::timezoneToGMTOffset($zone);
        $diff = null;
        if (Idno::site()->session()->isLoggedIn()) {
            $diff = (string) \Idno\Core\Time::printTimezoneDiff(\Idno\Core\Time::timezoneDiff($zone, Idno::site()->session()->currentUser()->getTimezone()));
        }

        return ['offset' => (int) $offset, 'gmt' => \Idno\Core\Time::printTimezoneOffset($offset), 'diff' => $diff];
    }

    /**
     * Whether the site blocks this email address.
     */
    public function emailIsBlocked(string $email): bool
    {
        return (bool) Idno::site()->config()->emailIsBlocked($email);
    }

    /**
     * What the page shell needs, computed from the given variables; the site's template object is left as it was.
     */
    public function shellVariables(array $vars): array
    {
        // A copy with no variables: the site's own template object is left as it was
        $copy = Idno::site()->template()->withVars([]);
        $copy->formatShellVariables($vars);

        return $copy->vars;
    }

    /**
     * Only `control-id` and `source-url` of `$vars` are used (the others are the pagination's own: a value there would replace the
     * count or the offset); the template escapes what it prints.
     */
    public function pagination(int $count, ?int $perPage = null, array $vars = []): string
    {
        $template = Idno::site()->template();
        $vars = array_intersect_key($vars, array_flip(['control-id', 'source-url']));

        return (string) $template->withVars($template->vars)->drawPagination($count, $perPage, $vars);
    }

    /**
     * The syndication services that can take a post of this content type, as a list.
     */
    public function syndicationServices(string $contentType): array
    {
        return array_values(Idno::site()->syndication()->getServices($contentType));
    }

    /**
     * Asks the listeners of `syndication/selected/<service>` whether the service is ticked on the form, for a reply to the shared page or for an account of the member.
     */
    public function syndicationSelected(string $service, ?string $username = null): mixed
    {
        $data = [
            'service' => $service,
            'reply-to' => $this->input('share_url'),
        ];
        if ($username !== null) {
            $data['username'] = $username;
            $data['syndicated-to'] = $this->input('syndicatedto');
        }

        return Idno::site()->events()->triggerEvent('syndication/selected/' . $service, $data, false);
    }

    /**
     * What a visitor may be told of an exception (`ExceptionMessage::forVisitor()`).
     */
    public function visitorMessage(\Throwable $exception): string
    {
        return \Idno\Core\ExceptionMessage::forVisitor($exception);
    }

    /**
     * Whether the viewer has this syndication service enabled.
     */
    public function syndicationHas(string $service): bool
    {
        return (bool) Idno::site()->syndication()->has($service);
    }

    /**
     * The accounts this syndication service has registered, as a list; empty for a service with none.
     */
    public function syndicationAccounts(string $service): array
    {
        $accounts = Idno::site()->syndication()->getServiceAccounts($service);

        return is_array($accounts) ? array_values($accounts) : [];
    }

    /**
     * The address as it is on the site's attachment host; unchanged when the site names none.
     */
    public function attachmentUrl(string $url): string
    {
        return (string) Idno::site()->config()->sanitizeAttachmentURL($url);
    }

    /**
     * The kinds of thing the share form offers, after plugins have added or removed some; `$types` when no plugin answers.
     */
    public function shareTypes(array $types): array
    {
        $result = Idno::site()->events()->triggerEvent('share/types', ['types' => $types], $types);

        return is_array($result) ? $result : $types;
    }

    /**
     * The text with its short addresses expanded, by the listeners of `url/expandintext`.
     */
    public function expandUrls(?object $object, string $text): string
    {
        return (string) Idno::site()->events()->triggerEvent('url/expandintext', ['object' => $object], $text);
    }

    /**
     * The post at this address of the site, or null.
     */
    public function localEntity(string $url): ?object
    {
        return Entity::getByURL($url) ?: null;
    }

    /**
     * The stored file at this address of the site, or null.
     */
    public function localFile(string $url): ?object
    {
        return File::getByURL($url) ?: null;
    }

    /**
     * The access groups the member with this id owns.
     */
    public function accessGroupsOf(string $ownerId): array
    {
        $groups = AccessGroup::get(['owner' => $ownerId]);

        return is_array($groups) ? array_values($groups) : [];
    }

    /**
     * The member's most recent post, or null when they have none.
     */
    public function latestPostOf(object $user): ?object
    {
        $posts = Entity::getFromX(null, ['owner' => $user->getID()], [], 1, 0);

        return is_array($posts) && $posts !== [] ? reset($posts) : null;
    }

    /**
     * Purified by the `text/filter` event (HTMLPurifier): what a member typed becomes safe markup.
     */
    public function sanitizeHtml(string $html): string
    {
        return (string) Idno::site()->template()->sanitize_html($html);
    }

    /**
     * The text with paragraph tags added where it has blank lines.
     */
    public function autop(string $html): string
    {
        return (string) Idno::site()->template()->autop($html);
    }

    /**
     * The extension escapes raw text before this runs. Only text is linked: not the inside of a tag (an attribute of
     * sanitized HTML), a link, a script, a style or a textarea.
     */
    public function parseUrls(string $html, string $attributes = ''): string
    {
        return (string) Idno::site()->template()->parseURLs($html, $attributes);
    }

    /**
     * Links the hashtags of the text: not inside a tag or a link, and no entity of a markup character is decoded (the legacy
     * method does both, for every template that calls it).
     */
    public function parseHashtags(string $html): string
    {
        return (string) Idno::site()->template()->parseHashtags($html);
    }

    /**
     * The links to a handle are built from `[\w]` characters and `urlencode()`; a reply target is only compared with
     * (twitter.com, github.com) or handed to the `template/parseusers` event, whose listeners build the markup.
     */
    public function parseUsers(string $html, string|array|null $inReplyTo = null): string
    {
        return (string) Idno::site()->template()->parseUsers($html, $inReplyTo);
    }

    /**
     * The address as it is shown to people: the site's own addresses lose their scheme, other addresses are kept.
     */
    public function displayUrl(string $url): string
    {
        return (string) Idno::site()->template()->makeDisplayURL($url);
    }

    /**
     * The address with `http://` put in front when it has no scheme the site knows, so it can be used in a link.
     */
    public function fixUrl(string $url): string
    {
        return (string) Idno::site()->template()->fixURL($url);
    }

    /**
     * The address to load a picture from: at present the address it was given.
     */
    public function proxiedImage(string $url, ?int $max = null, ?string $transform = null): string
    {
        return (string) Idno::site()->template()->getProxiedImageUrl($url, $max, $transform);
    }

    /**
     * A plain-text excerpt of the text of at most `$words` words.
     */
    public function sampleText(string $text, int $words = 32): string
    {
        return (string) Idno::site()->template()->sampleText($text, $words);
    }
}
