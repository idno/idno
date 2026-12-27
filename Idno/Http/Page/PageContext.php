<?php

declare(strict_types=1);

namespace Idno\Http\Page;

use Idno\Common\Entity;
use Idno\Entities\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything a site page knows and asks for while it serves one request: the input it was sent, the entity and member it
 * is about, and the assets, status, headers and caching it wants on the answer.
 *
 * A legacy `Idno\Common\Page` kept this in its own properties and in PHP's request arrays. A site page keeps it here instead,
 * and the context rides on the request itself (the attribute `_idno_page`), so it lasts for that one request and no longer.
 * It is made by the page lifecycle, not wired as a service. Read it with `PageContext::of($request)`.
 */
final class PageContext
{
    public const ATTRIBUTE = '_idno_page';

    /** The headers a page may ask caching of, by lower-case name */
    private const CACHING = ['cache-control' => 'Cache-Control', 'pragma' => 'Pragma', 'expires' => 'Expires'];

    /** @var array<string, mixed> */
    private array $inputs = [];

    /** @var array<string, mixed>|null the fields of a `json` input and of a JSON body, read on first use */
    private ?array $json = null;

    private bool $permalink = false;

    private ?Entity $entity = null;

    private ?User $owner = null;

    /** @var array<string, array<string, string>> */
    private array $assets = [];

    private int $status = 200;

    /** @var array<string, list<string>> */
    private array $headers = [];

    /** @var list<array{0: string, 1: string}> headers added only to a response whose status is 200 (a Markdown document's canonical link) */
    private array $headersOnSuccess = [];

    /** @var array<string, string> headers added only to a response that has none of the name (the type a router gives a request the page then answers in its own) */
    private array $defaultHeaders = [];

    /** @var array<string, bool> by lower-case name: whether the first value of the header replaces a header of that name another part set */
    private array $replacing = [];

    /** @var array<string, string|list<string>>|null by canonical name */
    private ?array $caching = null;

    /** @var list<string>|null */
    private ?array $arguments = null;

    /** @var array<string, mixed> */
    private array $replacedInputs = [];

    private bool $markdownSuffix = false;

    private ?PageRedirect $redirect = null;

    /** @var list<\Closure> */
    private array $afterResponse = [];

    /** @var object|null the page object the legacy listeners of this request's events are given (set by the page lifecycle) */
    private ?object $legacyPage = null;

    /** @var array<string, list<Upload>> files the site itself obtained for the request (fetched from an address), by field name */
    private array $attachedUploads = [];

    /** Makes the context of one request to one site page. */
    public function __construct(private readonly Request $request, private readonly SitePage $page)
    {
    }

    /**
     * The page object listeners of this request's events are told of, once the page has begun: what a plugin's listener written for a legacy page reads the
     * request through (`getInput()`, `uploads()`). Null before the page begins.
     *
     * @return object|null The page object, or null before the page begins.
     */
    public function legacyPage(): ?object
    {
        return $this->legacyPage;
    }

    /**
     * Records the page object that legacy listeners of this request's events are given. The page lifecycle calls it when the page begins.
     *
     * @param object $page The page object that legacy listeners of this request's events are given
     */
    public function setLegacyPage(object $page): void
    {
        $this->legacyPage = $page;
    }

    /**
     * The page context of a request.
     * @param Request $request The request the context was attached to
     * @return self The request's page context
     *
     * @throws \LogicException when the request's controller is not a site page, so no context was attached
     */
    public static function of(Request $request): self
    {
        $context = $request->attributes->get(self::ATTRIBUTE);
        if (!$context instanceof self) {
            throw new \LogicException('The request has no page context: its controller is not a site page.');
        }

        return $context;
    }

    /**
     * Whether the request carries a page context, that is, whether a site page is serving it.
     *
     * @param Request $request The request to look at
     * @return bool True when a site page is serving the request
     */
    public static function has(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) instanceof self;
    }

    /**
     * Stores this context on a request, where `of()` finds it.
     *
     * @param Request $request The request to store the context on
     */
    public function attachTo(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The request this context belongs to.
     *
     * @return Request The request being served
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * The site page (the controller's page marker) this context was made for.
     *
     * @return SitePage The marker of the page being served
     */
    public function page(): SitePage
    {
        return $this->page;
    }

    /**
     * An input of the request as text: a string or a number as sent, and anything else (a field sent as an array, `code[]=x` or `email[$gt]=a`, or no field)
     * an empty string, never an error.
     *
     * @param string $name The input's name
     * @return string The input as text; an empty string when it is missing or is not a string or number
     */
    public function text(string $name): string
    {
        $value = $this->input($name);

        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => '',
        };
    }

    /**
     * A file field of the request, read from the request's files (never `$_FILES`). Only a file PHP itself received through HTTP is
     * received: a path a request names in a field is never an upload. A field that holds a list of files, or no file, is missing.
     * PHP's size refusals are `TooLarge` and its other refusals `Failed`.
     *
     * A request body over `post_max_size` is thrown away whole by PHP (fields and files), so it looks like nothing chosen; the page's lifecycle
     * refuses a state-changing request like that before any controller runs (`Idno\Core\Upload::wasDropped()`), and only a request that
     * takes no form token (a signed one, a page with `formTokenReplacedBy`) can reach a controller with such a body: it is `Missing`.
     * The same for a chunked request that declares no `Content-Length`. A file the server did not accept at all (`file_uploads` off) is `Missing`.
     *
     * @param string $name The name of the file field
     * @return Upload The upload; `Missing` when the field holds no file, a list of files, or an empty name
     */
    public function file(string $name): Upload
    {
        $file = $name === '' ? null : $this->request->files->all()[$name] ?? null;
        if (!$file instanceof UploadedFile) {
            return Upload::missing();
        }

        return Upload::fromUploadedFile($file);
    }

    /**
     * Every file of a field, each with its own state: one file is a list of one, a list is each of its files, and nothing chosen is an empty list. The
     * files the page attached (`attachUpload()`) follow the request's own.
     *
     * @param string $name The name of the file field; an empty name gives an empty list
     *
     * @return list<Upload> The files of the field: the request's own first, then those the page attached; empty when none
     */
    public function files(string $name): array
    {
        return $name === '' ? [] : array_merge(Upload::listFrom($this->request->files->all()[$name] ?? null), $this->attachedUploads[$name] ?? []);
    }

    /**
     * Adds a file the site itself obtained (one fetched from an address a client gave, say) to the files of the request under a field name, so
     * `files()` returns it after the files the request carried and an entity that reads the request's files finds it. Build it with
     * `Upload::serverFile()`: a file a request names is never made an upload this way.
     *
     * @param string $name The field name to add the file under; an empty name adds nothing
     * @param Upload $upload The file the site obtained
     */
    public function attachUpload(string $name, Upload $upload): void
    {
        if ($name !== '') {
            $this->attachedUploads[$name][] = $upload;
        }
    }

    /**
     * An input of the request: its form fields (a POST over the query string; never a cookie), then what the page set
     * (setInput()), then the fields of a `json` input and of a JSON body (a request that is not a GET).
     *
     * @param string $name The input's name; an empty name gives the default
     * @param mixed $default What to return when no request field, page value or JSON field has the name
     * @return mixed The input's value, or $default
     */
    public function input(string $name, mixed $default = null): mixed
    {
        if ($name === '') {
            return $default;
        }

        return $this->requestField($name) ?? $this->dataField($name) ?? $default;
    }

    /**
     * A form field of the request alone (a POST field over a query field; never a cookie), unless the page replaced it (replaceInput()): null when
     * the request has none.
     *
     * @param string $name The form field's name
     * @return mixed The field's value; null when the request has none
     */
    public function requestField(string $name): mixed
    {
        if (isset($this->replacedInputs[$name])) {
            return $this->replacedInputs[$name];
        }
        foreach ([$this->request->request->all(), $this->request->query->all()] as $fields) {
            if (isset($fields[$name])) {
                return $fields[$name];
            }
        }

        return null;
    }

    /**
     * What a legacy page kept in its `data`: the value the page set (setInput()), else a field of a `json` input or of a JSON
     * body; null when there is none.
     *
     * @param string $name The field's name
     * @return mixed The value the page set, or the JSON field; null when there is none
     */
    public function dataField(string $name): mixed
    {
        if (isset($this->inputs[$name])) {
            return $this->inputs[$name];
        }

        return $this->json()[$name] ?? null;
    }

    /**
     * A value that stays under a request's own: input() gives it only when the request has none.
     *
     * @param string $name The input's name; an empty name sets nothing
     * @param mixed $value The value input() gives when the request has none
     */
    public function setInput(string $name, mixed $value): void
    {
        if ($name !== '') {
            $this->inputs[$name] = $value;
        }
    }

    /**
     * A value the page gives an input in place of the request's own, wherever the page's input is read (a page whose address says what it
     * shows, as the tag page's does, over a stray `q` of the query string).
     *
     * @param string $name The input's name; an empty name sets nothing
     * @param mixed $value The value that replaces the request's own for that input
     */
    public function replaceInput(string $name, mixed $value): void
    {
        if ($name !== '') {
            $this->replacedInputs[$name] = $value;
        }
    }

    /**
     * Whether the browser sent the request from script (an `X-Requested-With: XMLHttpRequest` request).
     *
     * @return bool True when the request is an `XMLHttpRequest`
     */
    public function isXhr(): bool
    {
        return $this->request->isXmlHttpRequest();
    }

    /**
     * Marks the page as the permalink of a post. Giving the post as well makes it the page's entity.
     *
     * @param bool $permalink True to mark the page as a post's permalink, false to clear the mark
     * @param Entity|null $entity The post, which becomes the page's entity when $permalink is true; null to leave the entity as it is
     */
    public function setPermalink(bool $permalink = true, ?Entity $entity = null): void
    {
        $this->permalink = $permalink;
        if ($permalink && $entity !== null) {
            $this->entity = $entity;
        }
    }

    /**
     * Whether the page is the permalink of a post.
     *
     * @return bool True when the page is a post's permalink
     */
    public function isPermalink(): bool
    {
        return $this->permalink;
    }

    /**
     * Sets the entity the page is about, or clears it with null.
     *
     * @param Entity|null $entity The entity the page is about; null for none
     */
    public function setEntity(?Entity $entity): void
    {
        $this->entity = $entity;
    }

    /**
     * The entity the page is about, or null when it is about none.
     *
     * @return Entity|null The entity, or null when the page is about none
     */
    public function entity(): ?Entity
    {
        return $this->entity;
    }

    /**
     * Sets the member whose content the page shows, or clears it with null.
     *
     * @param User|null $owner The member whose content the page shows; null for none
     */
    public function setOwner(?User $owner): void
    {
        $this->owner = $owner;
    }

    /**
     * The member whose content the page shows, or null.
     *
     * @return User|null The member, or null when the page shows no one's content
     */
    public function owner(): ?User
    {
        return $this->owner;
    }

    /**
     * Asks for an asset (a script or stylesheet) of a kind, such as `javascript` or `css`, under a name. A later call with the same name and kind replaces it.
     *
     * @param string $name The asset's name; an asset of the same name and kind is replaced
     * @param string $value The asset itself: the address of a script or stylesheet
     * @param string $class The kind of asset, such as `javascript` or `css`
     */
    public function setAsset(string $name, string $value, string $class): void
    {
        $this->assets[$class][$name] = $value;
    }

    /**
     * The assets asked for in one kind, by name. Empty when none were.
     *
     * @param string $class The kind of asset, such as `javascript` or `css`
     *
     * @return array<string, string> The assets of that kind, by name; empty when none were asked for
     */
    public function assets(string $class): array
    {
        return $this->assets[$class] ?? [];
    }

    /**
     * Sets the HTTP status the page answers with.
     *
     * @param int $status The HTTP status code
     */
    public function setStatus(int $status): void
    {
        $this->status = $status;
    }

    /**
     * The HTTP status the page answers with. It is 200 until the page sets another.
     *
     * @return int The HTTP status code
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * A header the page asks for. A header of the same name (in any letter case) is replaced, or, when `$replace` is false, added to.
     * Not for caching (`Cache-Control`, `Pragma`, `Expires`): that is `setCaching()`.
     * @param string $name The header's name; not `Cache-Control`, `Pragma` or `Expires`
     * @param string $value The header's value
     * @param bool $replace True to replace a header of that name, false to add another line beside it
     *
     * @throws \InvalidArgumentException for a caching header
     */
    public function addHeader(string $name, string $value, bool $replace = true): void
    {
        if (isset(self::CACHING[strtolower($name)])) {
            throw new \InvalidArgumentException('Caching is asked for with setCaching(), not as a header: ' . $name);
        }
        $key = $name;
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp($existing, $name) === 0) {
                $key = $existing;
                break;
            }
        }
        if ($replace || !isset($this->headers[$key])) {
            $this->replacing[strtolower($name)] = $replace;
        }
        $this->headers[$key] = $replace ? [$value] : [...($this->headers[$key] ?? []), $value];
    }

    /**
     * The page answers a conditional request: it last changed at `$lastChange` (a timestamp). When the request's copy is current (a GET or HEAD
     * whose `If-Modified-Since` is not before it, with no `If-None-Match`) the page stops here with `PageNotModified`, as a legacy page sent a
     * 304 and exited, and nothing after the call runs; otherwise it returns and the page goes on. A page calls this AFTER its own access checks,
     * as a legacy page called the gatekeeper: a viewer who may not see the page must be refused before it, never told the page is unchanged.
     * @param int $lastChange The Unix timestamp at which the page last changed
     *
     * @throws PageNotModified
     */
    public function answerConditionally(int $lastChange): void
    {
        if (ConditionalRequest::notModified($this->request, $lastChange)) {
            throw new PageNotModified();
        }
    }

    /**
     * The `Last-Modified` the page sends: the date of a timestamp.
     *
     * @param int $timestamp The Unix timestamp to send as the `Last-Modified` date
     */
    public function setLastModified(int $timestamp): void
    {
        $this->addHeader('Last-Modified', HttpDate::format($timestamp));
    }

    /**
     * A header the page gives an answer that has none of its own (the router's `Content-Type` for an XHR request, which the page's
     * shell replaces).
     *
     * @param string $name The header's name
     * @param string $value The header's value, used only when the response has no header of that name
     */
    public function addDefaultHeader(string $name, string $value): void
    {
        $this->defaultHeaders[$name] = $value;
    }

    /**
     * @return array<string, string> the default headers, by name
     */
    public function defaultHeaders(): array
    {
        return $this->defaultHeaders;
    }

    /**
     * Puts on a response what the page asked for as headers: its defaults where the response has none of that name, the headers it added
     * (each replacing or added to, as it asked), and on a 200 the ones that belong to a success. The one rule the controller's response
     * listener and a deprecated shell's write both follow.
     *
     * @param Response $response The response to put the headers on
     */
    public function applyTo(Response $response): void
    {
        foreach ($this->defaultHeaders as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
        foreach ($this->headers as $name => $values) {
            $response->headers->set($name, $values, $this->replacesHeader($name));
        }
        if ($response->getStatusCode() === 200) {
            foreach ($this->headersOnSuccess as [$name, $value]) {
                $response->headers->set($name, $value, false);
            }
        }
    }

    /**
     * A header that belongs only to an answer of status 200, whatever the page's own status said when it was drawn: the response
     * that is finally returned decides (a controller may answer 404 without telling the page). Added beside any other of its name.
     *
     * @param string $name The header's name
     * @param string $value The header's value
     */
    public function addHeaderOnSuccess(string $name, string $value): void
    {
        $this->headersOnSuccess[] = [$name, $value];
    }

    /**
     * @return list<array{0: string, 1: string}> the name and value of each, in the order they were added
     */
    public function headersOnSuccess(): array
    {
        return $this->headersOnSuccess;
    }

    /**
     * Whether a header of this name replaces one another part (a controller's response) already has, as opposed to being added
     * beside it: true unless the page began the header with `$replace` false.
     *
     * @param string $name The header's name, in any letter case
     * @return bool True when the header replaces one of that name already on the response, false when it is added beside it
     */
    public function replacesHeader(string $name): bool
    {
        return $this->replacing[strtolower($name)] ?? true;
    }

    /**
     * @return array<string, list<string>> the lines of each header the page added, by name
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * The caching headers (`Cache-Control`, `Pragma`, `Expires`) the page asks for: each name's lines (a string is one line, a list
     * several, as `setNoCache()` sent two `Cache-Control` lines), replacing what the page asked for under that name before and adding to
     * the names it asked for. A page that has asked owns the names it asked for: they are sent exactly as given, and PHP's own lines of
     * those names (the session's) are not sent.
     *
     * @param array<string, string|list<string>> $headers each caching header's name and its line or lines
     *
     * @throws \InvalidArgumentException for any other header
     */
    public function setCaching(array $headers): void
    {
        $caching = $this->caching ?? [];
        foreach ($headers as $name => $lines) {
            $canonical = self::CACHING[strtolower((string) $name)] ?? throw new \InvalidArgumentException('Only Cache-Control, Pragma and Expires are caching headers: ' . $name);
            $caching[$canonical] = $lines;
        }
        $this->caching = $caching;
    }

    /**
     * Whether the page has asked for caching headers. When it has, they are sent exactly as given.
     *
     * @return bool True when the page asked for caching headers
     */
    public function ownsCaching(): bool
    {
        return $this->caching !== null;
    }

    /**
     * @return array<string, string|list<string>> as the page gave them, by canonical name
     */
    public function caching(): array
    {
        return $this->caching ?? [];
    }

    /**
     * @return array<string, list<string>> the lines of each caching header the page asked for, in the order it asked
     */
    public function cachingLines(): array
    {
        return array_map(static fn (string|array $lines): array => array_values((array) $lines), $this->caching ?? []);
    }

    /**
     * The request's address as the server received it (path and query string, not normalised), as `Page::currentUrl()` reads it.
     *
     * @return string The path and query string as received, e.g. `/tag/php?page=2`
     */
    public function requestUri(): string
    {
        $uri = $this->request->server->get('REQUEST_URI');

        return is_string($uri) ? $uri : $this->request->getRequestUri();
    }

    /**
     * @param list<string> $arguments what the router matched in the address, in order
     */
    public function setArguments(array $arguments): void
    {
        $this->arguments = array_values($arguments);
    }

    /**
     * What the router matched in the address, as a legacy page's `$arguments` were: by default the route's parameters other
     * than `lead`, `slash` and the framework's own (`_route`, `_controller`), in order.
     *
     * @return list<string> The matched parts of the address, in order
     */
    public function arguments(): array
    {
        if ($this->arguments === null) {
            $arguments = [];
            $parameters = $this->request->attributes->get('_route_params', []);
            foreach (is_array($parameters) ? $parameters : [] as $name => $value) {
                $name = (string) $name;
                if ($name === 'lead' || $name === 'slash' || str_starts_with($name, '_')) {
                    continue;
                }
                $arguments[] = is_scalar($value) ? (string) $value : '';
            }
            $this->arguments = $arguments;
        }

        return $this->arguments;
    }

    /**
     * Whether the request's path had the `.md` suffix of a post's Markdown form (and was routed without it); the route sets it.
     *
     * @param bool $requested True when the path ended in `.md`
     */
    public function setMarkdownSuffix(bool $requested = true): void
    {
        $this->markdownSuffix = $requested;
    }

    /**
     * Whether the request's path ended in `.md`, asking for a post's Markdown form.
     *
     * @return bool True when the path ended in `.md`
     */
    public function markdownSuffixRequested(): bool
    {
        return $this->markdownSuffix;
    }

    /**
     * A forward the page made and went on from (`forward($location, false)`): the response carries it.
     *
     * @param PageRedirect|null $redirect The forward the page made; null to clear it
     */
    public function setRedirect(?PageRedirect $redirect): void
    {
        $this->redirect = $redirect;
    }

    /**
     * The forward the page made and went on from, or null.
     *
     * @return PageRedirect|null The forward, or null when the page made none
     */
    public function redirect(): ?PageRedirect
    {
        return $this->redirect;
    }

    /**
     * Work the page asks to be done once the visitor has the answer (`AfterResponse::run()`).
     *
     * @param \Closure $work The work to run after the response has been sent
     */
    public function afterResponse(\Closure $work): void
    {
        $this->afterResponse[] = $work;
    }

    /**
     * @return list<\Closure> the work, in the order the page asked for it
     */
    public function afterResponseWork(): array
    {
        return $this->afterResponse;
    }

    /**
     * @return array<string, mixed> the fields of the `json` parameter and of the request's body, when they are JSON
     */
    private function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        $fields = [];
        $field = $this->request->request->all()['json'] ?? $this->request->query->all()['json'] ?? null;
        if (is_string($field) && trim($field) !== '') {
            $fields = $this->merge($fields, self::decode($field));
        }
        if ($this->request->getRealMethod() !== 'GET') {
            $fields = $this->merge($fields, self::decode($this->request->getContent()));
        }

        return $this->json = $fields;
    }

    /**
     * The earlier fields win, as the legacy page merged what it parsed under what it had.
     *
     * @param array<string, mixed> $have   the fields found so far, which win
     * @param array<string, mixed> $parsed the fields of the next part
     * @return array<string, mixed> both, with the fields of $have where both have one
     */
    private function merge(array $have, array $parsed): array
    {
        return array_merge($parsed, $have);
    }

    /**
     * @param string $text The text to decode: the `json` parameter or the request's body
     *
     * @return array<string, mixed> the fields the JSON text holds; empty when it is empty or is not JSON
     */
    private static function decode(string $text): array
    {
        $text = trim(str_replace('[]"', '"', $text));
        if ($text === '') {
            return [];
        }
        $parsed = json_decode($text, true);

        return is_array($parsed) ? $parsed : [];
    }
}
