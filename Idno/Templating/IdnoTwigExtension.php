<?php

declare(strict_types=1);

namespace Idno\Templating;

use Idno\Portability\SettingsRedactor;
use Idno\Translation\LocalDates;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * What a Twig template can call to reach the rest of the template system and the site. Everything is a named function or
 * filter; there is no object for the site and no way to ask for a service or a class by name.
 *
 *  - `idno_include(name, vars)`: draws the template `name` as `$this->draw()` does in a `.tpl.php` file (the cascade, the
 *    type and then `default`, and what plugins and themes registered for the name), with the variables of the including
 *    template and the given ones over them; it can draw a `.tpl.php` file or another Twig template. Its output is
 *    HTML that was already drawn, so it is not escaped again. The included template draws with a COPY of the including
 *    template's variables: what an included template sets is not seen after it.
 *  - `slot(name)`: draws what plugins and themes registered for `name` with `extendTemplate()` and its relatives (the
 *    prepends, the extensions and the added content), and nothing else. Not escaped again, for the same reason.
 *  - `t(text, subs)`: the site's translation of `text`. Its result is an ordinary string: Twig escapes it as it does any other.
 *    `t_plural(singular, plural, count, subs)`: the form of a counted phrase for `count` in the page's language (`subs` is the count alone when empty;
 *    an ordinary string, escaped like `t()`'s; a float, a numeric string or nothing is a count by the whole part of the number, 0 otherwise, the largest integer for one too large).
 *    `t_html(text, subs)`: the same for a string that holds markup (the translated text is trusted: it is Idno's own or a
 *    translator's); each string in `subs` is escaped, a `Twig\Markup` one (a `{% set %}` capture, or what a safe function returned) is kept; `|raw` does NOT make a string `Markup`.
 *  - `local_date(format, timezone)`: a date for a person to read, in the page's language (`LocalDates`; the arguments are those of `date`, and the
 *    format is written as a literal from `LocalDates::SKELETONS`). Where the server has no `intl` extension, and in English, it is what `date` writes.
 *    A machine value (`datetime`, a microformat's value, a feed, a header) stays `date`.
 *  - The functions that need the site (the site's address and title, settings, the viewer, the page, forms, lookups) are
 *    `TemplateHelpers`; the request facts (`current_url()`, `current_path()`, `referrer()`) come from the RequestStack, empty
 *    without a request, and never ask the request for its host (`current_url()` is the site's configured address plus the request's URI, as
 *    `Page::currentUrl()` builds it); `entity_value()`, `http_url` and `setting()`'s refusal of secrets are here because they need nothing of the site.
 *
 * The functions marked safe return `Twig\Markup`, so another function can tell their output from a plain string.
 *
 * What is marked safe for HTML is exactly: `idno_include`, `slot`, `t_html`, `form_token`, `action_link`, `form_data`, `js_string`,
 * `pagination`, `mail_dark_css` (the constant style rules of the mail palette) and `mail_emphasise` (a sentence of a mail with its values in bold, all escaped) (functions); `sanitize_html`, `autop`, `parse_urls`, `parse_hashtags` and `parse_users` (filters). The last
 * four work on text and so ESCAPE their input first (`pre_escape`: raw text is escaped, sanitized HTML and `Markup` are
 * kept). `action_link`'s label and `form_data`'s argument are kept only when they are `Markup` (a capture, or the output of a safe
 * function) and escaped otherwise, so a plain string can never become markup by passing through them. `action_link` refuses an
 * address that is not relative to the site or http(s). `js_string` is for a DOUBLE-QUOTED HTML ATTRIBUTE that holds JavaScript (`onclick="..."`): it escapes the
 * string for JavaScript and then for the attribute (`ENT_COMPAT`), so inside a `<script>` element its `&quot;` would be text: a script uses `|e('js')` inside a quoted
 * string (`RawUsageTest` fails for a `js_string()` inside a `<script>` of core or a bundled plugin). Nothing else is safe: everything else is escaped by Twig as any string is.
 */
final class IdnoTwigExtension extends AbstractExtension
{
    /** What check-in maps ask for tiles while the `map_tile_url` setting is not set. */
    public const DEFAULT_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    /** What the engine and Twig itself put in a template's context: not variables of the template object. */
    public const BOOKKEEPING = ['_idno_type', '_idno_context', '_parent', '_seq', '_key', '_iterated', 'loop'];

    /**
     * Twig builds this once per environment. The container wires the four collaborators; a plugin has no reason to construct it.
     */
    public function __construct(
        private readonly TemplateTranslation $translation,
        private readonly TemplateHelpers $helpers,
        private readonly RequestStack $requests,
        private readonly LocalDates $dates,
        private readonly AssetVersions $assets,
    )
    {
    }

    /**
     * The functions a template can call. Twig reads this once when it builds the environment.
     *
     * These names are the whole vocabulary a template has for reaching the site: `{{ site_url('account/') }}`,
     * `{% if is_logged_in() %}`, `{{ t('Save') }}`. A plugin that needs another function registers its own Twig extension.
     */
    public function getFunctions(): array
    {
        $html = ['is_safe' => ['html']];

        return [
            new TwigFunction('idno_include', $this->includeTemplate(...), ['needs_context' => true, 'needs_environment' => true, 'is_safe' => ['html']]),
            new TwigFunction('slot', $this->slot(...), ['needs_context' => true, 'is_safe' => ['html']]),
            new TwigFunction('t', $this->translate(...)),
            new TwigFunction('t_plural', $this->translatePlural(...)),
            new TwigFunction('t_html', $this->translateHtml(...), $html),
            new TwigFunction('t_format', $this->translateFormat(...)),

            new TwigFunction('site_url', $this->siteUrl(...)),
            new TwigFunction('static_url', $this->staticUrl(...)),
            new TwigFunction('site_title', $this->siteTitle(...)),
            new TwigFunction('site_icons', $this->siteIcons(...)),
            new TwigFunction('setting', $this->setting(...)),
            new TwigFunction('map_tile_url', $this->mapTileUrl(...)),
            new TwigFunction('can_write', $this->canWrite(...)),
            new TwigFunction('can_add_users', $this->canAddUsers(...)),
            new TwigFunction('can_make_site_private', $this->canMakeSitePrivate(...)),
            new TwigFunction('legacy_tables_in_menu', $this->legacyTablesInMenu(...)),
            new TwigFunction('system_info', self::systemInfo(...)),
            new TwigFunction('extension_loaded', self::extensionLoaded(...)),
            new TwigFunction('version_compare', self::versionCompare(...)),
            new TwigFunction('content_types', $this->contentTypes(...)),
            new TwigFunction('content_type_for_post_type', $this->contentTypeForPostType(...)),

            new TwigFunction('current_user', $this->currentUser(...)),
            new TwigFunction('is_logged_in', $this->isLoggedIn(...)),
            new TwigFunction('is_admin', $this->isAdmin(...)),

            new TwigFunction('current_url', $this->currentUrl(...)),
            new TwigFunction('current_url_parts', $this->currentUrlParts(...)),
            new TwigFunction('current_path', $this->currentPath(...)),
            new TwigFunction('referrer', $this->referrer(...)),
            new TwigFunction('input', $this->input(...)),
            new TwigFunction('path_matches', $this->pathMatches(...)),
            new TwigFunction('is_permalink', $this->isPermalink(...)),
            new TwigFunction('is_permalink_for', $this->isPermalinkFor(...)),
            new TwigFunction('nav_current', $this->currentNavigationItem(...)),
            new TwigFunction('is_stream_page', $this->isStreamPage(...)),
            new TwigFunction('is_xhr', $this->isXhr(...)),
            new TwigFunction('is_secure', $this->isSecure(...)),
            new TwigFunction('page_icon', $this->pageIcon(...)),
            new TwigFunction('leaked_user', $this->leakedUser(...), ['needs_context' => true]),
            new TwigFunction('page_assets', $this->pageAssets(...)),
            new TwigFunction('page_owner', $this->pageOwner(...)),
            new TwigFunction('page_entity', $this->pageEntity(...)),
            new TwigFunction('http_status', $this->httpStatus(...)),
            new TwigFunction('login_url_for', $this->loginUrlFor(...)),
            new TwigFunction('url_with_var', $this->urlWithVar(...)),
            new TwigFunction('url_without_var', $this->urlWithoutVar(...)),
            new TwigFunction('current_url_without_var', $this->currentUrlWithoutVar(...)),
            new TwigFunction('body_classes', $this->bodyClasses(...)),

            new TwigFunction('form_token', $this->formToken(...), $html),
            new TwigFunction('action_link', $this->actionLink(...), $html),
            new TwigFunction('form_data', $this->formData(...), $html),
            new TwigFunction('js_string', self::jsString(...), $html),
            new TwigFunction('link_method', $this->linkMethod(...)),
            new TwigFunction('forget_variables', $this->forgetVariables(...), ['needs_context' => true]),
            new TwigFunction('next_input_id', $this->nextInputId(...)),
            new TwigFunction('upload_limits', $this->uploadLimits(...)),
            new TwigFunction('security_token', $this->securityToken(...)),
            new TwigFunction('timezone_options', $this->timezoneOptions(...)),
            new TwigFunction('timezone_info', $this->timezoneInfo(...)),
            new TwigFunction('email_is_blocked', $this->emailIsBlocked(...)),

            new TwigFunction('shell_variables', $this->shellVariables(...), ['needs_context' => true, 'needs_environment' => true]),
            new TwigFunction('pagination', $this->pagination(...), $html),
            new TwigFunction('syndication_services', $this->syndicationServices(...)),
            new TwigFunction('syndication_selected', $this->syndicationSelected(...)),
            new TwigFunction('share_types', $this->shareTypes(...)),
            new TwigFunction('expand_urls', $this->expandUrls(...)),

            new TwigFunction('local_entity', $this->localEntity(...)),
            new TwigFunction('local_file', $this->localFile(...)),
            new TwigFunction('access_groups_of', $this->accessGroupsOf(...)),
            new TwigFunction('latest_post_of', $this->latestPostOf(...)),

            new TwigFunction('entity_value', self::entityValue(...)),
            new TwigFunction('twitter_account_of', self::twitterAccountOf(...)),
            new TwigFunction('is_user', self::isUser(...)),
            new TwigFunction('is_entity', self::isEntity(...)),
            new TwigFunction('public_id', self::publicId(...)),
            new TwigFunction('annotation_anchor', self::annotationAnchor(...)),
            new TwigFunction('random_id', self::randomId(...)),
            new TwigFunction('default_avatar', self::defaultAvatar(...)),
            new TwigFunction('visitor_message', $this->visitorMessage(...)),
            new TwigFunction('profile_link', $this->profileLink(...)),
            new TwigFunction('embeds', self::embeds(...)),
            new TwigFunction('syndication_has', $this->syndicationHas(...)),
            new TwigFunction('syndication_accounts', $this->syndicationAccounts(...)),
            // What a mail is made of (Idno\Mail\MailDesign: pure, so none of these needs the site)
            new TwigFunction('mail_describe', self::mailDescribe(...)),
            new TwigFunction('mail_colour', self::mailColour(...)),
            new TwigFunction('mail_url', $this->mailUrl(...), ['needs_context' => true]),
            new TwigFunction('mail_site_name', $this->mailSiteName(...)),
            new TwigFunction('mail_font', self::mailFont(...)),
            new TwigFunction('mail_dark_css', self::mailDarkCss(...), $html),
            new TwigFunction('mail_emphasise', self::mailEmphasise(...), $html),
            new TwigFunction('mail_sentence', self::mailSentence(...)),
            new TwigFunction('mail_wrap', self::mailWrap(...)),
            new TwigFunction('mail_rule', self::mailRule(...)),
        ];
    }

    /**
     * The filters a template can apply with a pipe: `{{ post.body|sanitize_html }}`, `{{ link|http_url }}`,
     * `{{ post.body|sample_text(20) }}`.
     *
     * The four that work on text (`autop`, `parse_urls`, `parse_hashtags`, `parse_users`) escape their input first and
     * return markup, so Twig does not escape the result again. `sanitize_html` keeps the safe HTML it is given.
     */
    public function getFilters(): array
    {
        $text = ['is_safe' => ['html'], 'pre_escape' => 'html'];

        return [
            new TwigFilter('sanitize_html', $this->sanitizeHtml(...), ['is_safe' => ['html']]),
            new TwigFilter('autop', $this->autop(...), $text),
            new TwigFilter('parse_urls', $this->parseUrls(...), $text),
            new TwigFilter('parse_hashtags', $this->parseHashtags(...), $text),
            new TwigFilter('parse_users', $this->parseUsers(...), $text),
            new TwigFilter('local_date', $this->localDate(...), ['needs_environment' => true]),
            new TwigFilter('http_url', self::httpUrl(...)),
            new TwigFilter('link_url', self::linkUrl(...)),
            new TwigFilter('email_address', self::emailAddress(...)),
            new TwigFilter('form_urlencode', self::formUrlencode(...)),
            new TwigFilter('tag_texts', self::tagTexts(...)),
            new TwigFilter('identity_url', self::identityUrl(...)),
            new TwigFilter('to_int', self::toInt(...)),
            new TwigFilter('to_timestamp', self::toTimestamp(...)),
            new TwigFilter('ucfirst', self::ucfirst(...)),
            new TwigFilter('decode_entities', self::decodeEntities(...)),
            new TwigFilter('display_url', $this->displayUrl(...)),
            new TwigFilter('fix_url', $this->fixUrl(...)),
            new TwigFilter('proxied_image', $this->proxiedImage(...)),
            new TwigFilter('sample_text', $this->sampleText(...)),
            new TwigFilter('url_host', self::urlHost(...)),
            new TwigFilter('url_basename', self::urlBasename(...)),
            new TwigFilter('url_scheme', self::urlScheme(...)),
            new TwigFilter('alnum_only', self::alnumOnly(...)),
            new TwigFilter('base64_url', self::base64Url(...)),
            new TwigFilter('attachment_url', $this->attachmentUrl(...)),
            new TwigFilter('mail_one_line', self::mailOneLine(...)),
        ];
    }

    /**
     * Registers the visitor that turns `object.method(arguments)` in a template into a call of `callMethod()`. That is how a
     * template calls a public method of an object it was handed, such as `{{ post.getTitle() }}`.
     */
    public function getNodeVisitors(): array
    {
        return [new MethodCallNodeVisitor()];
    }

    /** @var array<class-string, array<string, bool>> whether a class has a PUBLIC method of exactly a name (class definitions do not change in a process) */
    private static array $fastMethods = [];

    /**
     * Whether the class declares a public method whose name is exactly $name (PHP matches method names without regard to case, Twig looks the
     * exact name up first and that name can be a getter's shorthand). Anything else is Twig's to answer.
     *
     * @param class-string $class the class to look in
     */
    private static function isPublicMethodNamed(string $class, string $name): bool
    {
        if (!method_exists($class, $name)) {
            return false;
        }
        try {
            $method = new \ReflectionMethod($class, $name);
        } catch (\ReflectionException) {
            // `Closure::__invoke()`, which Twig adds for a closure and PHP does not declare
            return false;
        }

        return $method->isPublic() && $method->getName() === $name;
    }

    /**
     * `object.name(arguments)` of a template (see MethodCallExpression): a public method of the object is called, and anything else is
     * what Twig's attribute access makes of it (a method by its shorthand name or in another letter case, `__call()`, a value that is not
     * an object, a template object, a missing method: null, or an error when `strict_variables` is on).
     *
     * @param array<int|string, mixed> $arguments the arguments the template passed to the method
     */
    public function callMethod(mixed $object, string $name, array $arguments, Environment $environment, \Twig\Source $source, bool $ignoreStrictCheck, int $line): mixed
    {
        if (is_object($object) && !$object instanceof \Twig\Template && (self::$fastMethods[$object::class][$name] ??= self::isPublicMethodNamed($object::class, $name))) {
            return $object->$name(...$arguments);
        }

        return \Twig\Extension\CoreExtension::getAttribute($environment, $source, $object, $name, $arguments, \Twig\Template::METHOD_CALL, false, $ignoreStrictCheck, false, $line);
    }

    /*
     * The functions and filters below pass what a template asks for to the site's helpers. They are methods of this extension, and not
     * closures over the helpers, so that Twig compiles a call in a template to a call of the method (`$this->extensions[...]->siteUrl()`)
     * and does not look the function up in the environment at run time: that look-up makes Twig build every function, filter, test,
     * token parser and operator of every extension before the first one is called, in every request that draws a template.
     */

    /**
     * A date for a person to read, in the page's language: `{{ post.created|local_date('j F Y') }}`, or with a time zone,
     * `{{ event.starts|local_date('j F Y, H:i', 'Europe/London') }}`.
     *
     * The date and the zone are read as Twig's `date` reads them, so a timestamp, a date string, a `DateTimeInterface` and null
     * all work. Without the `intl` extension, and in English, the result is what `date` would write. Keep `date` for values a
     * machine reads (a `datetime` attribute, a feed).
     *
     * @param \DateTimeInterface|string|int|null $date the moment to show: a timestamp, a date string, a date object, or null for now
     * @param \DateTimeZone|string|false|null $timezone as for Twig's `date`
     */
    public function localDate(Environment $environment, mixed $date, string $format, mixed $timezone = null): string
    {
        // Twig's own conversion first, so a timestamp, a string, null and the timezone cases are those of `|date`
        $converted = $environment->getExtension(\Twig\Extension\CoreExtension::class)->convertDate($date, $timezone);

        return $this->dates->format($converted, $format, $this->translation->locale());
    }

    /**
     * The address of a page on the site, built from its configured address: `<a href="{{ site_url('account/settings/') }}">`.
     * With no path it is the address of the home page.
     */
    public function siteUrl(string $path = ''): string
    {
        return $this->helpers->siteUrl($path);
    }

    /**
     * The address of a static file the site ships (a stylesheet, a script, a picture): `<img src="{{ static_url('gfx/logos/logo.png') }}">`.
     * A file that is there carries `?v=` and a hash of its content (`AssetVersions`), so a cache never serves an old copy of a changed file.
     */
    public function staticUrl(string $path = ''): string
    {
        return $this->assets->versioned($this->helpers->staticUrl($path), $path);
    }

    /**
     * The title the administrator gave the site: `<title>{{ site_title() }}</title>`.
     */
    public function siteTitle(): string
    {
        return $this->helpers->siteTitle();
    }

    /**
     * The site's icons, as the page head links them.
     *
     * @return array<string, mixed> the icon addresses, grouped by where they apply (the site's defaults, the page's own)
     */
    public function siteIcons(): array
    {
        return $this->helpers->siteIcons();
    }

    /**
     * Whether the viewer may publish on this site: `{% if can_write() %}<a href="{{ site_url('new/') }}">New post</a>{% endif %}`.
     */
    public function canWrite(): bool
    {
        return $this->helpers->canWrite();
    }

    /**
     * Whether the site takes new users (the `users/add/check` event decides, as `Config::canAddUsers()` does):
     * `{% if can_add_users() %}` shows the registration link.
     */
    public function canAddUsers(): bool
    {
        return $this->helpers->canAddUsers();
    }

    /**
     * Whether the administrator may make the site private (the `site/walledgarden/check` event decides, as
     * `Config::canMakeSitePrivate()` does): `{% if can_make_site_private() %}` shows the setting.
     */
    public function canMakeSitePrivate(): bool
    {
        return $this->helpers->canMakeSitePrivate();
    }

    /**
     * Whether the admin menu lists the tables an upgrade from Idno 1.x left: `{% if legacy_tables_in_menu() %}`.
     */
    public function legacyTablesInMenu(): bool
    {
        return $this->helpers->legacyTablesInMenu();
    }

    /**
     * What the admin's about and diagnostics pages and the plugin requirement labels say of the software: `idno` (the version),
     * `build` and `php` (the running PHP's version). `{{ system_info().php }}` prints the PHP version.
     *
     * @return array{idno: mixed, build: mixed, php: string} the Idno version, its build and the PHP version, by those keys
     */
    public static function systemInfo(): array
    {
        return [
            'idno' => \Idno\Core\Version::version(),
            'build' => \Idno\Core\Version::build(),
            'php' => phpversion(),
        ];
    }

    /**
     * Whether the PHP extension of that name is loaded: `{% if extension_loaded('intl') %}`.
     */
    public static function extensionLoaded(mixed $name): bool
    {
        return extension_loaded(self::text($name));
    }

    /**
     * PHP's `version_compare()` of two version numbers: -1, 0 or 1. `{% if version_compare(system_info().php, '8.4') >= 0 %}`.
     */
    public static function versionCompare(mixed $installed, mixed $required): int
    {
        return version_compare(self::text($installed), self::text($required));
    }

    /**
     * The content types the site offers (notes, articles, photos, and whatever plugins add), as the objects that registered them:
     * `{% for type in content_types() %}`.
     *
     * @return list<object> the registered content types, in registration order
     */
    public function contentTypes(): array
    {
        return $this->helpers->contentTypes();
    }

    /**
     * The content type object for an IndieWeb post type (`note`, `article`, `photo`, ...), or null when no content type answers to it:
     * `{% set type = content_type_for_post_type('note') %}`.
     */
    public function contentTypeForPostType(string $type): ?object
    {
        return $this->helpers->contentTypeForPostType($type);
    }

    /**
     * The member who is viewing the page, or null for a visitor who is not signed in: `{% set me = current_user() %}`.
     */
    public function currentUser(): ?object
    {
        return $this->helpers->currentUser();
    }

    /**
     * Whether the viewer is signed in: `{% if is_logged_in() %}`.
     */
    public function isLoggedIn(): bool
    {
        return $this->helpers->isLoggedIn();
    }

    /**
     * Whether the viewer is a signed-in administrator: `{% if is_admin() %}`.
     */
    public function isAdmin(): bool
    {
        return $this->helpers->isAdmin();
    }

    /**
     * A value the current page's request carries by that name (a query string or form value), or `$default` when there is none or no page:
     * `{{ input('q') }}`. It is the visitor's own text, so Twig escapes it when it is printed.
     */
    public function input(string $name, mixed $default = null): mixed
    {
        return $this->helpers->input($name, $default);
    }

    /**
     * Whether the page being served matches `$path`, as the page's `doesPathMatch()` reads it: `{% if path_matches('/account/*') %}`.
     */
    public function pathMatches(string $path): bool
    {
        return $this->helpers->pathMatches($path);
    }

    /**
     * Whether a page is being served and it is not a permalink page: a stream, a listing, an admin page. False when there is no page.
     * `{% if is_stream_page() %}`.
     */
    public function isStreamPage(): bool
    {
        return $this->helpers->isStreamPage();
    }

    /**
     * Whether the page being served is a permalink page (one post's or one member's own page): `{% if is_permalink() %}`.
     */
    public function isPermalink(): bool
    {
        return $this->helpers->isPermalink();
    }

    /**
     * How an action link is sent: 'POST' (a hidden form that holds the form token) or 'GET' (a plain link); see `Actions::linkMethod()`.
     * `{% set method = link_method(options.method) %}`.
     */
    public function linkMethod(mixed $method): string
    {
        return \Idno\Core\Actions::linkMethod($method);
    }

    /**
     * The key of the side navigation item that is the page being served (`home`, `profile`, `search`, `drafts`, `settings`, `admin`
     * or `login`), or an empty string for any other page: `<li{% if nav_current() == 'home' %} class="active"{% endif %}>`.
     */
    public function currentNavigationItem(): string
    {
        return $this->helpers->currentNavigationItem();
    }

    /**
     * Whether the page being served is the permalink of this very entity. A post listed on a profile page is not on its own page,
     * so its template asks this and not `is_permalink()`: `{% if is_permalink_for(object) %}`.
     */
    public function isPermalinkFor(mixed $entity): bool
    {
        return $this->helpers->isPermalinkFor($entity);
    }

    /**
     * Whether the page was asked for by script and wants a fragment rather than a whole page: `{% if is_xhr() %}`.
     */
    public function isXhr(): bool
    {
        return $this->helpers->isXhr();
    }

    /**
     * Whether the request was made over HTTPS: `{% if is_secure() %}`.
     */
    public function isSecure(): bool
    {
        return $this->helpers->isSecure();
    }

    /**
     * The address of the current page's icon (the owner's picture, or the site's), empty with no page: `<img src="{{ page_icon()|http_url }}" alt="">`.
     */
    public function pageIcon(): string
    {
        return $this->helpers->pageIcon();
    }

    /**
     * Only the page shell calls this. It hands on the user that icon lookups left on the site's template object, when the
     * template that asks is that object (see `TemplateHelpers::siteTemplateUser()`): `{% set user = leaked_user() %}`.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them
     */
    public function leakedUser(array $context): ?object
    {
        $template = $context['_idno_context'] ?? null;

        return is_object($template) ? $this->helpers->siteTemplateUser($template) : null;
    }

    /**
     * The page's assets of one type (as `Page::getAssets()` gives them), keyed by address, for the shell to link:
     * `{% for url in page_assets('javascript') %}`.
     *
     * @return array<string, string> the asset addresses of that type, each keyed by address
     */
    public function pageAssets(string $type): array
    {
        return $this->helpers->pageAssets($type);
    }

    /**
     * The member whose page this is (a profile, a post's author), or null: `{% set owner = page_owner() %}`.
     */
    public function pageOwner(): ?object
    {
        return $this->helpers->pageOwner();
    }

    /**
     * The post or member that the current page is the permalink of, or null for any other page: `{% set entity = page_entity() %}`.
     */
    public function pageEntity(): ?object
    {
        return $this->helpers->pageEntity();
    }

    /**
     * The HTTP status the page is being answered with, 200 for an ordinary page: `{% if http_status() == 404 %}`.
     */
    public function httpStatus(): int
    {
        return $this->helpers->httpStatus();
    }

    /**
     * The address of the login page that sends the member on to `$path` once they are signed in: `<a href="{{ login_url_for(current_path()) }}">`.
     */
    public function loginUrlFor(string $path): string
    {
        return $this->helpers->loginUrlFor($path);
    }

    /**
     * An address with one query value set: `{{ url_with_var('page', '2') }}` adds or changes `page=2` on the current page's address.
     * A third argument names another address to start from.
     */
    public function urlWithVar(string $name, string $value, string $url = ''): string
    {
        return $this->helpers->urlWithVar($name, $value, $url);
    }

    /**
     * An address with one query value taken off: `{{ url_without_var(current_url(), 'page') }}`.
     */
    public function urlWithoutVar(string $url, string $name): string
    {
        return $this->helpers->urlWithoutVar($url, $name);
    }

    /**
     * The current page's address with one query value taken off: `{{ current_url_without_var('page') }}`.
     */
    public function currentUrlWithoutVar(string $name): string
    {
        return $this->helpers->currentUrlWithoutVar($name);
    }

    /**
     * The CSS classes of the page's `<body>`, empty without a page: `<body class="{{ body_classes() }}">`.
     */
    public function bodyClasses(): string
    {
        return $this->helpers->bodyClasses();
    }

    /**
     * The hidden fields that make a form safe to submit (the token for `$action` and the time it was made), as markup for
     * inside a `<form>`: `{{ form_token(current_path()) }}`. A form that changes anything needs it.
     */
    public function formToken(string $action): Markup
    {
        return new Markup($this->helpers->formToken($action), 'UTF-8');
    }

    /**
     * The page links under a list of `$count` items, `$per_page` to a page (the site's default when null), as markup:
     * `{{ pagination(total) }}`. Only `control-id` and `source-url` of `$vars` are used; the rest are the pagination's own.
     *
     * @param array<string, mixed> $vars the pagination's settings: `control-id` and `source-url` are read, the rest are passed on as they are
     */
    public function pagination(int $count, ?int $per_page = null, array $vars = []): Markup
    {
        return new Markup($this->helpers->pagination($count, $per_page, $vars), 'UTF-8');
    }

    /**
     * The syndication services offered for a content type, by name: `{% for service in syndication_services('note') %}`.
     * Each is a network the member can send a post to as well as publishing it here.
     *
     * @return list<string> the names of the services (an empty list when none is offered)
     */
    public function syndicationServices(string $contentType): array
    {
        return $this->helpers->syndicationServices($contentType);
    }

    /**
     * Asks the service's `syndication/selected/<service>` listeners whether the form should have the service (and account) ticked:
     * `{% if syndication_selected('mastodon', account.username) %}checked{% endif %}`. What comes back is whatever the listeners return.
     */
    public function syndicationSelected(string $service, ?string $username = null): mixed
    {
        return $this->helpers->syndicationSelected($service, $username);
    }

    /**
     * The kinds of thing a share form offers, after plugins have had their say through the `share/types` event: pass the list, print what comes back.
     *
     * @param array<string, string> $types the share types offered before plugins change them, by name and label
     * @return array<string, string> the share types after the `share/types` listeners have run, by name and label
     */
    public function shareTypes(array $types): array
    {
        return $this->helpers->shareTypes($types);
    }

    /**
     * The text after the `url/expandintext` event has run, which is where plugins write short addresses out in full: `{{ expand_urls(object, text) }}`.
     */
    public function expandUrls(?object $object, string $text): string
    {
        return $this->helpers->expandUrls($object, $text);
    }

    /**
     * The post or member on this site that an address names, or null when it names none: `{% set post = local_entity(reply_to) %}`.
     */
    public function localEntity(string $url): ?object
    {
        return $this->helpers->localEntity($url);
    }

    /**
     * The stored file on this site that an address names, or null: `{% set file = local_file(photo_url) %}`.
     */
    public function localFile(string $url): ?object
    {
        return $this->helpers->localFile($url);
    }

    /**
     * The access groups a member owns, by the member's record id, for the audience picker of a form: `{% for group in access_groups_of(me.getID()) %}`.
     *
     * @return list<object> the access groups the member owns (an empty list when they own none)
     */
    public function accessGroupsOf(string $ownerId): array
    {
        return $this->helpers->accessGroupsOf($ownerId);
    }

    /**
     * The newest entity the member owns, or null when there is none: `{% set latest = latest_post_of(user) %}`.
     */
    public function latestPostOf(object $user): ?object
    {
        return $this->helpers->latestPostOf($user);
    }

    /**
     * The HTML after the site's purifier has taken out anything unsafe (scripts, event handlers) and kept the safe markup:
     * `{{ post.body|sanitize_html }}`. The result is marked safe, so use this for HTML a person or another site wrote.
     */
    public function sanitizeHtml(mixed $html): string
    {
        return $this->helpers->sanitizeHtml(self::text($html));
    }

    /**
     * Text with blank lines turned into paragraphs and single line breaks into `<br>`: `{{ post.body|autop }}`.
     * Its input is escaped first, unless it is already sanitized HTML or markup.
     */
    public function autop(mixed $html): string
    {
        return $this->helpers->autop(self::text($html));
    }

    /**
     * Turns the plain web addresses in text into links: `{{ comment.body|parse_urls('rel="nofollow"') }}`. The optional
     * argument is attribute text the template wrote itself and is put in each link tag; never pass what a person typed.
     * Its input is escaped first, unless it is already sanitized HTML or markup.
     */
    public function parseUrls(mixed $html, string $attributes = ''): string
    {
        return $this->helpers->parseUrls(self::text($html), $attributes);
    }

    /**
     * Turns `#hashtags` in text into links to the site's tag pages: `{{ post.body|parse_hashtags }}`.
     * Its input is escaped first, unless it is already sanitized HTML or markup.
     */
    public function parseHashtags(mixed $html): string
    {
        return $this->helpers->parseHashtags(self::text($html));
    }

    /**
     * Turns `@name` mentions in text into links to the people they name: `{{ post.body|parse_users }}`. `$in_reply_to` is the
     * address (or addresses) of the post being replied to, so a bare name can be read as a person on that site.
     * Its input is escaped first, unless it is already sanitized HTML or markup.
     *
     * @param string|array<int|string, mixed>|null $in_reply_to the address or addresses of the post being replied to; null when it is not a reply
     */
    public function parseUsers(mixed $html, string|array|null $in_reply_to = null): string
    {
        return $this->helpers->parseUsers(self::text($html), $in_reply_to);
    }

    /**
     * An address on this site given the scheme the page is being served with (http or https); the address of another site is left as it is.
     * `<img src="{{ src|display_url|http_url }}">`. It is plain text, and Twig escapes it.
     */
    public function displayUrl(mixed $url): string
    {
        return $this->helpers->displayUrl(self::text($url));
    }

    /**
     * An address with `http://` put in front of it when it has none of the schemes a profile may name (`https:`, `mailto:`, `tel:`, a handle with `@`, and
     * the other messaging schemes): `{{ link|fix_url|http_url }}`.
     */
    public function fixUrl(mixed $url): string
    {
        return $this->helpers->fixUrl(self::text($url));
    }

    /**
     * The address to load a picture from: `<img src="{{ image|proxied_image }}" alt="">`. It is where the site would route a picture
     * of another site through an image proxy; today it returns the address as it is. `$max` and `$transform` (`square`) are for that proxy.
     */
    public function proxiedImage(mixed $url, ?int $max = null, ?string $transform = null): string
    {
        return $this->helpers->proxiedImage(self::text($url), $max, $transform);
    }

    /**
     * The first `$words` words of a text with its tags removed, with ` ...` after them when the text was longer: `{{ post.body|sample_text(20) }}`.
     */
    public function sampleText(mixed $text, int $words = 32): string
    {
        return $this->helpers->sampleText(self::text($text), $words);
    }

    /**
     * Whether the viewer has the syndication service (a service is offered only where its checker says the viewer has it enabled):
     * `{% if syndication_has('mastodon') %}`.
     */
    public function syndicationHas(string $service): bool
    {
        return $this->helpers->syndicationHas($service);
    }

    /**
     * The accounts of a syndication service, each `['username' => ..., 'name' => ...]` and whatever else the service registered; none for a service with no account.
     * `{% for account in syndication_accounts('mastodon') %}`.
     *
     * @return list<array<string, mixed>> the accounts, each with at least `username` and `name`
     */
    public function syndicationAccounts(string $service): array
    {
        return $this->helpers->syndicationAccounts($service);
    }

    /**
     * An address on the site's attachment host, when the site names one (`attachment_base_host`): the address as it is
     * otherwise. `<img src="{{ photo.url|attachment_url }}">`.
     */
    public function attachmentUrl(mixed $url): string
    {
        return $this->helpers->attachmentUrl(self::text($url));
    }

    /**
     * How a profile draws one of a member's addresses: `['url', 'icon', 'class', 'display']` (see ProfileLink). `url` is the address
     * as `fix_url` fixes it, which is never a `javascript:` or `data:` address; `display` is plain text and is escaped like any string.
     * `{% set link = profile_link(address) %}<a href="{{ link.url }}" rel="me">{{ link.display }}</a>`.
     *
     * @return array{url: string, icon: string, class: string, display: string, site: string} how to draw the link: its address, icon name, CSS class, text to show and the website's name
     */
    public function profileLink(mixed $url): array
    {
        $typed = self::text($url);

        return ProfileLink::describe($typed, $this->helpers->fixUrl(ProfileLink::expandHandle($typed)));
    }

    /**
     * The players and pictures a post's text links to (see EmbedFinder): a list of `['kind', 'id']`.
     * `{% for embed in embeds(post.body) %}`.
     *
     * @return list<array{kind: string, id: string}> each player or picture found, by its kind and its id on that service
     */
    public static function embeds(mixed $text): array
    {
        return EmbedFinder::find(self::text($text));
    }

    /**
     * The host of an address (`parse_url()`), an empty string for an address with none: `{{ link|url_host }}`.
     */
    public static function urlHost(mixed $url): string
    {
        return (string) parse_url(self::text($url), PHP_URL_HOST);
    }

    /**
     * The scheme of an address (`parse_url()`), an empty string for an address with none: `{{ link|url_scheme }}`.
     */
    public static function urlScheme(mixed $url): string
    {
        return (string) parse_url(self::text($url), PHP_URL_SCHEME);
    }

    /**
     * The text with everything but ASCII letters, digits and spaces removed: `{{ title|alnum_only }}`.
     */
    public static function alnumOnly(mixed $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9 ]/', '', self::text($value));
    }

    /**
     * The path (below the static address) of the picture a user without one is given: one of five, by the user's public id.
     * `<img src="{{ static_url(default_avatar(public_id(user))) }}" alt="">`.
     */
    public static function defaultAvatar(mixed $uuid): string
    {
        $number = 1 + (hexdec(substr(md5(self::text($uuid)), 0, 15)) % 5);

        return 'gfx/users/default-' . str_pad((string) abs($number), 2, '0', STR_PAD_LEFT) . '.png';
    }

    /**
     * The last segment of the path of an address (`basename(parse_url($url, PHP_URL_PATH))`), an empty string for an address with no
     * path: `{{ file_url|url_basename }}` is `photo.jpg` for `https://example.com/files/photo.jpg`.
     */
    public static function urlBasename(mixed $url): string
    {
        return basename((string) parse_url(self::text($url), PHP_URL_PATH));
    }

    /**
     * The URL-safe base64 of a value (`Webservice::base64UrlEncode()`): how an address travels in the query of a link.
     * `?url={{ link|base64_url }}`.
     */
    public static function base64Url(mixed $value): string
    {
        return \Idno\Core\Webservice::base64UrlEncode(self::text($value));
    }

    /**
     * The id an entity publishes (`Entity::publicId()`): the one to print where other sites and readers will hold it, an empty string
     * for anything but an entity: `{{ public_id(object) }}`.
     */
    public static function publicId(mixed $value): string
    {
        return $value instanceof \Idno\Common\Entity ? $value->publicId() : '';
    }

    /**
     * The id of the page anchor of an annotation (`Entity::annotationAnchor()`): the one a comment's link and its menu's "Copy link" end in.
     * `<li id="{{ annotation_anchor(key) }}">`.
     */
    public static function annotationAnchor(mixed $key): string
    {
        return \Idno\Common\Entity::annotationAnchor(self::text($key));
    }

    /**
     * Whether a value is an entity (`$value instanceof \Idno\Common\Entity`): `{% if is_entity(object) %}`.
     */
    public static function isEntity(mixed $value): bool
    {
        return $value instanceof \Idno\Common\Entity;
    }

    /**
     * An identifier for a part of a form that a page may show more than once: 32 hexadecimal digits from `md5(mt_rand())`.
     * `<div id="editor-{{ random_id() }}">`. It is not a secret and not for security.
     */
    public static function randomId(): string
    {
        return md5((string) mt_rand());
    }

    /**
     * What a visitor is told of an exception (the site's rule: its message when it was written for visitors, else that something went
     * wrong, and the message itself only when `debug` is set); empty for a value that is not an exception. `<p>{{ visitor_message(exception) }}</p>`.
     */
    public function visitorMessage(mixed $exception): string
    {
        return $exception instanceof \Throwable ? $this->helpers->visitorMessage($exception) : '';
    }

    /**
     * Draws another template in place: `{{ idno_include('entity/shell', {object: post}) }}`. See the class comment for the variables it sees
     * and why its output is not escaped again. Throws a `RuntimeError` when the calling template was not drawn through the template system.
     *
     * @param array<string, mixed> $context the template's variables, as Twig has them
     * @param array<string, mixed> $vars the variables to add to (or replace in) the ones the calling template has, for the included template
     */
    public function includeTemplate(Environment $environment, array $context, string $name, array $vars = []): Markup
    {
        $template = self::templateContext($context);

        return new Markup((string) $template->withVars(array_merge(self::variablesOf($environment, $context), $vars))->draw($name), 'UTF-8');
    }

    /**
     * The variables of a template as its object has them: the context holds Twig's globals (`app`, ...) and its own bookkeeping
     * (`_parent`, `loop`, ...) and the engine's, and none of those is a variable of the template.
     *
     * @param array<string, mixed> $context the template's variables as Twig has them, with the bookkeeping and the globals
     * @return array<string, mixed> only the variables of the template itself
     */
    private static function variablesOf(Environment $environment, array $context): array
    {
        // The context is the largest of the two (every variable of the page), so it is the globals that are looked at one by one
        static $bookkeeping = null;
        $bookkeeping ??= array_flip(self::BOOKKEEPING);
        $variables = array_diff_key($context, $bookkeeping);
        foreach ($environment->getGlobals() as $key => $value) {
            if (array_key_exists($key, $variables) && $variables[$key] === $value) {
                unset($variables[$key]);
            }
        }

        return $variables;
    }

    /**
     * What the page shell needs, computed from the variables of the template that asks: `{% set shell = shell_variables() %}`.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them
     * @return array<string, mixed> the variables the shell template uses, by name
     */
    public function shellVariables(Environment $environment, array $context): array
    {
        return $this->helpers->shellVariables(self::variablesOf($environment, $context));
    }

    /**
     * Draws what plugins and themes registered for `$name`: `{{ slot('shell/form-data') }}`. An empty string when nothing is registered.
     * Throws a `RuntimeError` when the calling template was not drawn through the template system.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them
     */
    public function slot(array $context, string $name): Markup
    {
        return new Markup((string) self::templateContext($context)->drawSlot($name), 'UTF-8');
    }

    /**
     * The site's translation of `$text`, with each `%s` filled in from `$subs` in order: `{{ t('Heading %s', [2]) }}`.
     * It is an ordinary string, so Twig escapes it.
     *
     * @param array<int, mixed> $subs the values for the `%s` in the text, in order
     */
    public function translate(string $text, array $subs = []): string
    {
        return $this->translation->translate($text, $subs);
    }

    /**
     * The form of a counted phrase for a count, in the page's language: `{{ t_plural('%d comment', '%d comments', total) }}`.
     * `$subs` is the count alone when it is empty.
     *
     * @param array<int, mixed> $subs the values for the specifiers in the chosen form, in order; the count alone when empty
     */
    public function translatePlural(string $singular, string $plural, int|float|string|null $count, array $subs = []): string
    {
        return $this->translation->plural($singular, $plural, self::countOf($count), $subs);
    }

    /**
     * A count from a template: 0 for what is no number, the largest integer (so the "other" form) for a number that is
     * not finite or does not fit an integer, else its whole part.
     */
    private static function countOf(int|float|string|null $count): int
    {
        if (!is_numeric($count)) {
            return 0;
        }
        $number = (float) $count;

        return is_finite($number) && abs($number) < 9.2e18 ? (int) $number : PHP_INT_MAX;
    }

    /**
     * The translation of a sentence with a `%s` for each value that is filled in later (`mail_emphasise()`, `mail_sentence()`): the
     * translated text with every specifier numbered (`%1$s`, `%2$s`, ...), which a translation may put in another order.
     * `{{ mail_sentence(t_format('%s commented on %s'), [name, title]) }}`.
     */
    public function translateFormat(string $text): string
    {
        return $this->translation->translate($text, array_map(static fn (int $n): string => '%' . $n . '$s', range(1, 9)));
    }

    /**
     * The translation of a string that holds markup: the text is trusted, so only what is put into it is escaped.
     * `{{ t_html('Posted by <a href="%s">%s</a>', [profile_url, name]) }}`.
     *
     * @param array<int, mixed> $subs the values for the `%s` in the text, in order; each is escaped unless it is `Markup`
     */
    public function translateHtml(string $text, array $subs = []): Markup
    {
        $escaped = array_map(static function (mixed $sub): mixed {
            if ($sub instanceof Markup) {
                return (string) $sub;
            }

            return is_string($sub) || $sub instanceof \Stringable ? htmlspecialchars((string) $sub, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $sub;
        }, $subs);

        return new Markup($this->translation->translate($text, $escaped), 'UTF-8');
    }

    /**
     * A setting of the site, null for one that is a secret (by name or by what it holds: `SettingsRedactor`'s rule) or that templates
     * may not read: `{{ setting('title') }}`.
     */
    public function setting(string $name): mixed
    {
        // A name the rule would remove is not even asked for
        if (SettingsRedactor::redact([$name => 'x'], null) === []) {
            return null;
        }
        $value = $this->helpers->setting($name);

        return SettingsRedactor::redact([$name => $value], null)[$name] ?? null;
    }

    /**
     * The address check-in maps ask their tiles from: OpenStreetMap's public tile server while the setting is not set, the setting when it is a web address, and
     * an empty string (no map) when it is empty or is anything else. A tile address is public (every viewer's browser sends it, key included), so it is not
     * redacted as a setting is; it may hold no white space, control character, quote or angle bracket, so it can be written into an attribute.
     * `<div data-tiles="{{ map_tile_url() }}">`.
     */
    public function mapTileUrl(): string
    {
        $configured = $this->helpers->mapTileSetting();
        if ($configured === null) {
            return self::DEFAULT_TILE_URL;
        }
        $configured = trim($configured);

        return preg_match('~\Ahttps?://[^\s"\'<>\\\\\x00-\x1f\x7f]+\z~i', $configured) === 1 ? $configured : '';
    }

    /**
     * The full address of the page being served (the site's configured address plus the request's path and query), empty without a request:
     * `{{ current_url() }}`.
     */
    public function currentUrl(): string
    {
        $request = $this->requests->getCurrentRequest();

        return $request === null ? '' : $this->helpers->currentUrlFor(self::requestUri($request));
    }

    /**
     * The request's URI exactly as the server gave it (what the legacy code reads from `$_SERVER['REQUEST_URI']`), without
     * asking the request for its host, scheme or full URI: those validate the Host header, which a request that Symfony rejected
     * and the legacy router serves anyway has malformed, and they are the visitor's words, never the site's address.
     */
    private static function requestUri(\Symfony\Component\HttpFoundation\Request $request): string
    {
        return (string) $request->server->get('REQUEST_URI', '');
    }

    /**
     * The parts of the page's address (`parse_url()` of the site's configured address, with the request URI as `path`), empty without a request.
     * `{{ current_url_parts().host }}`.
     *
     * @return array<string, mixed> the parts as `parse_url()` names them, with `path` the request URI (an empty array without a request)
     */
    public function currentUrlParts(): array
    {
        $request = $this->requests->getCurrentRequest();

        return $request === null ? [] : $this->helpers->currentUrlPartsFor(self::requestUri($request));
    }

    /**
     * The path of the page being served, without its query: `{{ current_path() }}` is `/account/settings/`. Empty without a request.
     */
    public function currentPath(): string
    {
        $request = $this->requests->getCurrentRequest();

        return $request === null ? '' : (string) parse_url(self::requestUri($request), PHP_URL_PATH);
    }

    /**
     * The address of the page the visitor came from, as their browser reported it; empty when it did not or there is no request.
     * It is the visitor's own word, so Twig escapes it when it is printed.
     */
    public function referrer(): string
    {
        $request = $this->requests->getCurrentRequest();

        return $request === null ? '' : (string) $request->headers->get('referer', '');
    }

    /**
     * A link that submits a signed POST form: `{{ action_link(site_url('admin/users'), t('Delete'), {user: user.getID(), action: 'delete'}, {class: 'danger', confirm: true, 'confirm-text': t('Are you sure?')}) }}`.
     * The label is markup only when it is `Markup` (a capture, the output of a safe
     * function) and is escaped otherwise; the url must be relative to the site or http(s), else nothing is drawn (`forms/link` escapes the class, title
     * and confirmation text; the helper percent-encodes the url's characters that end an attribute). `$options` takes `class`, `confirm`,
     * `confirm-text`, `title` and `method`.
     *
     * @param array<string, mixed> $data the form fields the link submits, by name
     * @param array<string, mixed> $options how the link looks and behaves: `class`, `confirm`, `confirm-text`, `title` and `method`
     */
    public function actionLink(string $url, string|\Stringable $label, array $data = [], array $options = []): Markup
    {
        if (!self::isLinkableAddress($url)) {
            return new Markup('', 'UTF-8');
        }

        return new Markup($this->helpers->actionLink($url, self::markup($label), $data, $options), 'UTF-8');
    }

    /**
     * Content for the page shell's form area (or, in an XHR request, for the place it is called from): markup (a `Markup`);
     * any other string is escaped. `{{ form_data(form_html) }}`.
     */
    public function formData(string|\Stringable $html): Markup
    {
        return new Markup($this->helpers->formData(self::markup($html)), 'UTF-8');
    }

    /**
     * Takes the named variables off the template object the file was drawn on, as the `.tpl.php` file it replaces did (`unset($this->vars[...])`):
     * the controls whose callers set their variables on the page's own template with `__()` and then draw them. The variables of the file
     * being drawn are its own snapshot, so it goes on as it was; nothing happens when the file was drawn from another Twig template (the
     * object is then the copy that `idno_include()` made). `{% do forget_variables(['name', 'value']) %}`.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them
     * @param list<string>         $names   the names of the variables to remove from the template object
     */
    public function forgetVariables(array $context, array $names): void
    {
        $template = $context['_idno_context'] ?? null;
        if ($template instanceof PhpTemplateContext) {
            $template->forgetVariables($names);
        }
    }

    /**
     * A value as one single-quoted JavaScript string, for a DOUBLE-QUOTED HTML ATTRIBUTE that holds script (`onclick`, an Alpine `x-data`); never for the
     * inside of a `<script>` element, where `|e('js')` in a quoted string is the way. The string is
     * escaped for JavaScript (a backslash, a quote, a line break and the two line separators) and then for the double-quoted attribute it
     * is in, so it reads back as the same text and can end neither the string nor the attribute. It is markup (a `Markup`) because it is
     * already escaped. `<button onclick="confirmDelete({{ js_string(title) }})">`.
     */
    public static function jsString(mixed $value): Markup
    {
        $script = "'" . strtr(self::text($value), ['\\' => '\\\\', "'" => "\\'", "\r" => '\\r', "\n" => '\\n', "\u{2028}" => '\\u2028', "\u{2029}" => '\\u2029']) . "'";

        return new Markup(htmlspecialchars($script, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8'), 'UTF-8');
    }

    /**
     * The address of an action link or a link a form draws: http(s) or relative to the site, as `UrlValidator::linkUrl()` reads it; empty otherwise.
     * `<a href="{{ target|link_url }}">`.
     */
    public static function linkUrl(mixed $url): string
    {
        return \Idno\Core\UrlValidator::linkUrl(self::text($url));
    }

    /**
     * An email address with every character removed that an address cannot hold (`FILTER_SANITIZE_EMAIL`): `<a href="mailto:{{ user.email|email_address }}">`.
     */
    public static function emailAddress(mixed $address): string
    {
        return (string) filter_var(self::text($address), FILTER_SANITIZE_EMAIL);
    }

    /**
     * A mail's HTML template says what the shell should know about the mail: `subject`, `preheader` and `reason` (all plain text).
     * It prints nothing: `{{ mail_describe({subject: t('Welcome'), preheader: '', reason: ''}) }}`.
     *
     * @param array<string, mixed> $about what the shell should know: `subject`, `preheader` and `reason`, as plain text
     */
    public static function mailDescribe(array $about): string
    {
        \Idno\Mail\MailDesign::describe($about);

        return '';
    }

    /**
     * A light colour of the mail palette, for an inline style: `mail_colour('card', 'background-color')`.
     */
    public static function mailColour(string $role, string $property = 'color'): string
    {
        return \Idno\Mail\MailDesign::colour($role, $property);
    }

    /**
     * An address on the site for a LINK IN A MAIL: the address the mail adapter handed to the draw (`mail_address`: the site's configured `url` as written, with its own
     * scheme), else `site_url()`. A mail is read long after the request that made it and by someone else, so its links never take their scheme from that request.
     * `<a href="{{ mail_url('account/settings/') }}">`.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them; `mail_address` is read from it
     */
    public function mailUrl(array $context, string $path = ''): string
    {
        $address = $context['mail_address'] ?? null;

        return (is_string($address) && $address !== '' ? $address : $this->helpers->siteUrl()) . $path;
    }

    /**
     * The name of the site for a mail: its title on one line, or its host name when it has none. `{{ mail_site_name() }}`.
     */
    public function mailSiteName(): string
    {
        $name = \Idno\Mail\MailDesign::oneLine($this->helpers->siteTitle());

        return $name !== '' ? $name : (string) self::urlHost($this->helpers->siteUrl());
    }

    /**
     * The typefaces of a mail (those of preformatted text when `mono`): `font-family: {{ mail_font() }}`.
     */
    public static function mailFont(bool $mono = false): string
    {
        return $mono ? \Idno\Mail\MailDesign::FONT_MONO : \Idno\Mail\MailDesign::FONT;
    }

    /**
     * The dark colours of every role of the palette, as the style rules the mail shell holds (constant text of the palette: safe for the style element).
     * `<style>{{ mail_dark_css() }}</style>`.
     */
    public static function mailDarkCss(): Markup
    {
        return new Markup(\Idno\Mail\MailDesign::darkCss(), 'UTF-8');
    }

    /**
     * A sentence with a `%s` for each value, the values in bold: the sentence and the values are escaped here.
     * `{{ mail_emphasise(t_format('%s commented on %s'), [name, title]) }}`.
     *
     * @param array<array-key, mixed> $values the values that fill the `%s` places, in order
     */
    public static function mailEmphasise(mixed $format, mixed $values): Markup
    {
        return new Markup(\Idno\Mail\MailDesign::emphasise($format, is_array($values) ? $values : []), 'UTF-8');
    }

    /**
     * The same sentence for a plain-text mail: the values as they are, each on one line.
     * `{{ mail_sentence(t_format('%s commented on %s'), [name, title]) }}`.
     *
     * @param array<array-key, mixed> $values the values that fill the `%s` places, in order
     */
    public static function mailSentence(mixed $format, mixed $values): string
    {
        return \Idno\Mail\MailDesign::sentence($format, is_array($values) ? $values : []);
    }

    /**
     * A value as one line of text, for a mail: nothing a person typed can start a line or a header of the mail's own. `{{ subject|mail_one_line }}`.
     */
    public static function mailOneLine(mixed $value): string
    {
        return \Idno\Mail\MailDesign::oneLine($value);
    }

    /**
     * Plain text wrapped to a mail's width (an address longer than a line is left whole), every line starting with `prefix`: `{{ body|mail_wrap('> ') }}`.
     */
    public static function mailWrap(mixed $text, string $prefix = ''): string
    {
        return \Idno\Mail\MailDesign::wrapText($text, \Idno\Mail\MailDesign::TEXT_WIDTH, $prefix);
    }

    /**
     * The line of `=` under a heading of a plain-text mail: `{{ heading }}` then `{{ mail_rule(heading) }}`.
     */
    public static function mailRule(mixed $heading): string
    {
        return \Idno\Mail\MailDesign::rule($heading);
    }

    /**
     * A post's stored tags as a list of texts, whatever the value holds (`Idno\Core\Tags::texts()`): the tag row draws them escaped.
     * `{% for tag in post.tags|tag_texts %}`.
     *
     * @return list<string> one text for each tag (an empty list when the value holds none)
     */
    public static function tagTexts(mixed $value): array
    {
        return \Idno\Core\Tags::texts($value);
    }

    /**
     * `urlencode()`: a space is `+`, as the tag links of a post have always been written (Twig's own `url_encode` writes `%20`).
     * `<a href="{{ site_url('tag/' ~ tag|form_urlencode) }}">`.
     */
    public static function formUrlencode(mixed $value): string
    {
        return urlencode(self::text($value));
    }

    /**
     * What a form that takes files says and checks about the server's limits (`TemplateHelpers::uploadLimits()`): `{{ upload_limits(true).text }}`.
     * Pass true for a form that takes several files at once.
     */
    public function uploadLimits(mixed $several = false): array
    {
        return $this->helpers->uploadLimits((bool) $several);
    }

    /**
     * The number that makes the id of a form control unique on the page: the site's one counter, which every control that gives itself an id counts on.
     * `<input id="field-{{ next_input_id() }}">`.
     */
    public function nextInputId(): int
    {
        return $this->helpers->nextInputId();
    }

    /**
     * The token a form carries for an action at a time (`Forms::token()`). `form_token()` writes the whole hidden fields; this is the
     * token alone, for a form that writes its own.
     */
    public function securityToken(mixed $action, mixed $time): string
    {
        return $this->helpers->securityToken(self::text($action), self::text($time));
    }

    /**
     * The time zones for a select: identifier => label (`(GMT+01:00) Europe, London`), in the order PHP lists them, as of now.
     * `{% for id, label in timezone_options() %}<option value="{{ id }}">{{ label }}</option>{% endfor %}`.
     *
     * @return array<string, string> the label of each time zone, by its identifier
     */
    public function timezoneOptions(): array
    {
        return $this->helpers->timezoneOptions();
    }

    /**
     * What the page says of a time zone: `offset` (seconds from UTC now), `gmt` (the offset as `+01:00`) and `diff`, how far it is from the
     * logged-in member's own zone in words (empty when it is the same; null for a visitor who is not logged in).
     * `{{ timezone_info('Europe/London').gmt }}`.
     *
     * @return array{offset: int, gmt: string, diff: ?string} the zone's offset in seconds, the offset as text and how far it is from the member's own zone
     */
    public function timezoneInfo(string $zone): array
    {
        return $this->helpers->timezoneInfo($zone);
    }

    /**
     * Whether the site's blocked-email setting covers this address: `{% if email_is_blocked(user.email) %}`.
     */
    public function emailIsBlocked(mixed $email): bool
    {
        return $this->helpers->emailIsBlocked(self::text($email));
    }

    /**
     * An address a link may point to: http(s) (or scheme-relative `//host`) as `UrlValidator::httpUrl()` reads it, or relative
     * to the site (a path, a query or a fragment: no scheme, no backslash, no white space or control character, not `//`).
     */
    private static function isLinkableAddress(string $url): bool
    {
        return $url === '' || \Idno\Core\UrlValidator::linkUrl($url) !== '';
    }

    /**
     * The address, or '' for any other scheme than http and https (and an address with a character a URL cannot hold).
     * Put every address a person or another site supplied through it before it goes in `href` or `src`: `<a href="{{ link|http_url }}">`.
     */
    public static function httpUrl(mixed $url): string
    {
        return \Idno\Core\UrlValidator::httpUrl($url instanceof \Stringable ? (string) $url : $url);
    }

    /**
     * An attribute of an entity as it is stored, as the `.tpl.php` templates read it (`$object->name`). An array is read by key, a method is never called.
     * `{{ entity_value(object, 'body') }}`.
     */
    public static function entityValue(mixed $object, string $name): mixed
    {
        if (is_array($object)) {
            return $object[$name] ?? null;
        }
        if (!is_object($object)) {
            return null;
        }
        if (method_exists($object, '__get') || (property_exists($object, $name) && (new \ReflectionProperty($object, $name))->isPublic())) {
            return $object->$name;
        }

        return null;
    }

    /**
     * Whether a value is a user (`$value instanceof \Idno\Entities\User`): `{% if is_user(owner) %}`.
     */
    public static function isUser(mixed $value): bool
    {
        return $value instanceof \Idno\Entities\User;
    }

    /**
     * `(int) $value`, as PHP casts it (a non-numeric string is 0, `'12abc'` is 12): `{{ input('page')|to_int }}`.
     */
    public static function toInt(mixed $value): int
    {
        return is_scalar($value) || $value === null ? (int) $value : 0;
    }

    /**
     * The Unix time a date the author typed means, as `strtotime()` reads it in the site's time zone; 0 for text that is not a date
     * (the old templates passed `false` on to `date()`, which treated it as 0). `{{ event.starts|to_timestamp|date('c') }}`.
     */
    public static function toTimestamp(mixed $value): int
    {
        if (!is_scalar($value) && $value !== null && !$value instanceof \Stringable) {
            return 0;
        }
        $time = strtotime(self::text($value));

        return $time === false ? 0 : $time;
    }

    /**
     * The text with its first byte upper-cased when that is an ASCII letter, as PHP's `ucfirst()` does (Twig's `capitalize` lower-cases the rest): `{{ name|ucfirst }}`.
     */
    public static function ucfirst(mixed $value): string
    {
        return is_scalar($value) || $value === null || $value instanceof \Stringable ? ucfirst(self::text($value)) : '';
    }

    /**
     * The text with its HTML character references (named, decimal and hexadecimal, quotes included) read as the characters they stand for,
     * as `html_entity_decode()` reads them. It is plain text, so Twig escapes it as it does any string: a note stored with `&amp;` or `&lt;` in it is
     * shown as the characters it was written with. `{{ post.title|decode_entities }}`.
     */
    public static function decodeEntities(mixed $value): string
    {
        return is_scalar($value) || $value === null || $value instanceof \Stringable ? html_entity_decode(self::text($value)) : '';
    }

    /**
     * The address a profile may name as one of its identities (`rel="me"`): an http(s) address as `httpUrl()` reads it, or a `mailto:`,
     * `sms:` or `tel:` address (any letter case, surrounding white space removed) that holds no white space or control character; an
     * empty string for anything else (`javascript:`, `data:`, `vbscript:`, a bare word). The result is printed escaped, like any value.
     * `<a rel="me" href="{{ address|identity_url }}">`.
     */
    public static function identityUrl(mixed $url): string
    {
        if (!is_string($url) && !$url instanceof \Stringable) {
            return '';
        }
        $url = trim((string) $url);
        $http = \Idno\Core\UrlValidator::httpUrl($url);
        if ($http !== '') {
            return $http;
        }
        if (preg_match('/^(?:mailto|sms|tel):/i', $url) === 1 && preg_match('/[\s\x00-\x1f\x7f]/', $url) === 0) {
            return $url;
        }

        return '';
    }

    /**
     * The Twitter account a person's profile names, without its `@`, or an empty string: the first profile address that is a
     * handle (`@name`) or an address on twitter.com with a name in it. `{{ twitter_account_of(owner) }}`.
     */
    public static function twitterAccountOf(mixed $owner): string
    {
        $profile = self::entityValue($owner, 'profile');
        $addresses = is_array($profile) ? ($profile['url'] ?? null) : null;
        if (!is_array($addresses)) {
            return '';
        }
        foreach ($addresses as $address) {
            if (!is_string($address) || $address === '') {
                continue;
            }
            if ($address[0] === '@' && preg_match('/\@[a-z0-9_]+/i', $address) === 1) {
                return str_replace('@', '', $address);
            }
            if (str_replace('www.', '', (string) parse_url($address, PHP_URL_HOST)) === 'twitter.com'
                && preg_match('/https?:\/\/(www\.)?twitter\.com\/(#!\/)?@?([^\/]*)/', $address, $matches) === 1
                && !empty($matches[3])) {
                return str_replace('@', '', $matches[3]);
            }
        }

        return '';
    }

    /**
     * A value as markup for the page: `Markup` is kept as it is and anything else is escaped.
     */
    private static function markup(string|\Stringable $value): string
    {
        return $value instanceof Markup ? (string) $value : htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A value as text: null is the empty string.
     */
    private static function text(mixed $value): string
    {
        return $value === null ? '' : (string) $value;
    }

    /**
     * The template object a template was drawn on, which `idno_include()` and `slot()` need.
     *
     * @param array<string, mixed> $context the calling template's variables, as Twig has them
     * @throws RuntimeError when the template was not drawn through the template system
     */
    private static function templateContext(array $context): PhpTemplateContext
    {
        $template = $context['_idno_context'] ?? null;
        if (!$template instanceof PhpTemplateContext) {
            throw new RuntimeError('idno_include() and slot() can only be used in a template drawn through the template system');
        }

        return $template;
    }
}
