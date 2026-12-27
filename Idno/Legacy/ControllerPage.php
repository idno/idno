<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Common\Page;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Page\HttpDate;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageEnded;
use Idno\Http\Page\PageRedirect;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Markdown\MarkdownRequest;
use Idno\Templating\ShellHeaders;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The current page (Idno::site()->currentPage()) of a request a controller serves. Templates, helpers and plugins ask the
 * current page for the request's input, address, entity, owner and status; this answers them from the PageContext of the
 * request instead of the superglobals and the page's own properties, and where a legacy page exits (a refusal, a missing page,
 * a forward) it throws what the controller turns into a response.
 *
 * It does not run Component's constructor (no init(), no event hooks, no routes): building one neither makes it the
 * current page nor triggers `page/ready`; the controller's caller does that.
 *
 * No inherited member may send a header, set the process's status, echo or exit for a page a controller serves. Each member of
 * `Page` that would is overridden here to work from the request and record its effect on the context (headers, status, a
 * redirect), or throws a \LogicException naming the method: `get()`, `post()` and the like are the router's dispatch, which a
 * controller replaces. `Tests\Kernel\ControllerPageMembersTest` walks the members of `Page` and fails for a new one that is neither.
 */
final class ControllerPage extends Page
{
    private readonly PageContext $context;

    /**
     * @param PageContext|null $context null is the home page of a request for `/`
     * @param bool $xhrFromStart false leaves the XHR flag off until startXhr(): a legacy page's flag was set by the router's
     *                           `<method>_xhr` call, after the page was built and had said `page/ready`
     */
    public function __construct(?PageContext $context = null, bool $xhrFromStart = true)
    {
        $this->context = $context ?? new PageContext(Request::create('/'), new SitePage('Idno\Pages\Homepage'));
        $this->xhr = $xhrFromStart && $this->context->isXhr();
        $this->arguments = $this->context->arguments();
    }

    /**
     * The context of the request this page stands for, which holds its input, status, headers and entity.
     */
    public function context(): PageContext
    {
        return $this->context;
    }

    /**
     * Does nothing. A page a controller serves is set up by the controller's caller, not here.
     */
    public function init()
    {
    }

    /**
     * The name of the page a controller serves, as its `#[SitePage]` gives it.
     */
    public function pageClassName(): string
    {
        return $this->context->page()->name;
    }

    /**
     * Answers as `Page::getInput()` does, line for line: the request's form field (else a non-null default) goes through the
     * filter, and only when that is null is what the page holds (setInput(), a JSON payload) looked at; so a non-null default
     * hides the page's own values. The filter runs again on the result when the first answer was empty.
     *
     * @param  string        $name    The name of the field; an empty name gives null
     * @param  mixed         $default What to give when the page has no value for the field; null for none
     * @param  callable|null $filter  Called with the name and the value, and returns the value to use; null for no filter
     * @return mixed The field's value, or the default, or null when there is none
     */
    public function getInput($name, $default = null, ?callable $filter = null)
    {
        if (empty($name)) {
            return null;
        }
        $value = null;

        // What `Input::getInput()` answered from `$_REQUEST`
        $request = $this->context->requestField((string) $name);
        if ($request === null && $default !== null) {
            $request = $default;
        }
        if ($filter !== null) {
            $request = call_user_func($filter, $name, $request);
        }

        if ($request !== null) {
            $value = $request;
        } else {
            $data = $this->context->dataField((string) $name);
            if ($data !== null) {
                $value = $data;
            }
        }
        if ($value === null && $default !== null) {
            $value = $default;
        }
        if ($filter !== null && empty($request)) {
            $value = call_user_func($filter, $name, $value);
        }

        return $value;
    }

    /**
     * Sets a request field for this request only, as legacy code does to hand a value to a template.
     *
     * @param string $name  The name of the field
     * @param mixed  $value The value that input() gives for it from now on
     */
    public function setInput($name, $value)
    {
        $this->context->setInput((string) $name, $value);
    }

    /**
     * The files of the request from the context (the request's files, never `$_FILES`), then the ones code attached to it.
     *
     * @param  string $name The name of the form field the files came in
     * @return \Idno\Http\Page\Upload[] The files of that field; empty when there are none
     */
    public function uploads(string $name): array
    {
        return $this->context->files($name);
    }

    /**
     * Adds a file the site itself obtained to the files of the request, which the context holds, so that the page and the entities it saves read the same ones.
     */
    public function attachUpload(string $name, \Idno\Http\Page\Upload $upload): void
    {
        $this->context->attachUpload($name, $upload);
    }

    /**
     * A legacy page parsed a JSON payload into this array. The context reads one on demand (input()), so there is nothing here.
     */
    public function &data(): array
    {
        $data = [];

        return $data;
    }

    /**
     * Whether the request is an XHR request, as startXhr() recorded.
     */
    public function xhr(): bool
    {
        return $this->xhr;
    }

    /**
     * Sets the XHR flag the request asks for (what `get_xhr()` did).
     */
    public function startXhr(): void
    {
        $this->xhr = $this->context->isXhr();
    }

    /**
     * Sets the HTTP status of the answer.
     */
    public function setResponse(int $code)
    {
        $this->context->setStatus($code);
    }

    /**
     * The HTTP status the answer has so far.
     */
    public function response(): int
    {
        return $this->context->status();
    }

    /**
     * Sets the post the page is about. Anything that is not an entity clears it.
     *
     * @param mixed $entity The post; anything but an Entity clears it
     */
    public function setEntity($entity)
    {
        $this->context->setEntity($entity instanceof Entity ? $entity : null);
    }

    /**
     * The post the page is about, or null.
     */
    public function getEntity(): ?Entity
    {
        return $this->context->entity();
    }

    /**
     * Clears the post the page is about.
     */
    public function removeEntity()
    {
        $this->context->setEntity(null);
    }

    /**
     * Records whether the page is the permalink of a post, and which post.
     */
    public function setPermalink(bool $status = true, ?Entity $entity = null)
    {
        $this->context->setPermalink($status, $entity);
    }

    /**
     * Whether the page is the permalink of a post.
     *
     * @return bool True when the page is a post's permalink
     */
    public function isPermalink()
    {
        return $this->context->isPermalink();
    }

    /**
     * Sets the member whose page this is. Anything that is not a member is ignored.
     *
     * @param mixed $user The member; anything but a User changes nothing
     */
    public function setOwner($user)
    {
        if ($user instanceof User) {
            $this->context->setOwner($user);
        }
    }

    /**
     * The member whose page this is, or false when there is none (as the legacy method answers).
     *
     * @return \Idno\Entities\User|false The member, or false when the page has no owner
     */
    public function getOwner()
    {
        return $this->context->owner() ?? false;
    }

    /**
     * Records a stylesheet or script address the page wants drawn, under a class such as `css` or `javascript`.
     */
    public function setAsset(string $name, string $value, string $class)
    {
        $this->context->setAsset($name, $value, $class);
    }

    /**
     * The assets recorded under the class, or false when there are none (as the legacy method answers).
     *
     * @param  string $class The kind of asset, such as `css` or `javascript`
     * @return array<string, string>|false The addresses by name, or false when none were recorded
     */
    public function getAssets(string $class)
    {
        $assets = $this->context->assets($class);

        return $assets === [] ? false : $assets;
    }

    /**
     * The address of this request: the site's configured address with the request's path and query. Returned as its parts when `$tokenise` is true, otherwise as one string.
     *
     * @param  bool $tokenise True to get the address as the array parse_url() gives; false for one string
     * @return string|array<string, mixed> The address, as one string or as its parts
     */
    public function currentUrl($tokenise = false)
    {
        $url         = parse_url((string) Idno::site()->config()->url);
        $url['path'] = $this->context->requestUri();

        return $tokenise ? $url : self::buildUrl($url);
    }

    /**
     * The `Referer` header of the request, or an empty string.
     */
    public function referrer(): string
    {
        return (string) $this->context->request()->headers->get('Referer', '');
    }

    /**
     * The same as referrer(): the `Referer` header of the request, or an empty string.
     *
     * @return string The header's value; empty when the request has none
     */
    public function getReferrer()
    {
        return $this->referrer();
    }

    /**
     * The old algorithm, quirks included: ranges are keyed as written (a space after a comma stays in the key), a tie is broken by
     * taking 1 off the quality (the old code wrote that as the octal literal `000000000001`) and the first of the ordered ranges
     * decides. The header is the request's `Accept`, else the one a web server passed on as `REDIRECT_HTTP_ACCEPT`.
     *
     * @param  string $contentType     The content type, such as `application/json`
     * @param  bool   $ignore_priority True to ask only whether the type appears anywhere in the header
     * @return bool True when the request accepts the type (by default: when it is the first choice of the header); false when there is no header
     */
    public function isAcceptedContentType($contentType, $ignore_priority = false)
    {
        $request = $this->context->request();
        $accept = (string) $request->headers->get('Accept', '');
        if ($accept === '') {
            // (a web server that rewrote the request passes the header on under this name)
            $accept = (string) $request->server->get('REDIRECT_HTTP_ACCEPT', '');
        }
        if ($accept === '') {
            return false;
        }
        if ($ignore_priority) {
            return substr_count($accept, (string) $contentType) > 0;
        }
        $types = [];
        foreach (explode(',', $accept) as $range) {
            $q = 1;
            if (strpos($range, ';q=')) {
                [$range, $q] = explode(';q=', $range);
            }
            while (in_array($q, $types)) {
                $q -= 1;
            }
            $types[$range] = $q;
        }
        arsort($types);
        foreach ($types as $type => $value) {
            return $type == $contentType;
        }

        return false;
    }

    /**
     * Asks that the page is not cached by the browser or a shared cache.
     */
    public function setNoCache()
    {
        // what `Page::setNoCache()` sent: two `Cache-Control` lines and a `Pragma`; the session's `Expires` is left as it is
        $this->context->setCaching(['Cache-Control' => ['no-store, no-cache, must-revalidate, max-age=0', 'post-check=0, pre-check=0'], 'Pragma' => 'no-cache']);
    }

    /**
     * Sends the date the page last changed as its `Last-Modified` (an HTTP-date, `HttpDate::format()`).
     */
    public function setLastModifiedHeader(int $timestamp)
    {
        $this->context->addHeader('Last-Modified', HttpDate::format($timestamp));
    }

    /**
     * Answers a conditional request: the page last changed at `$timestamp`. A GET or HEAD whose `If-Modified-Since` is not before it, with no
     * `If-None-Match`, stops the page here with `PageNotModified` (answered 304 with no body), as the legacy page sent the 304 and exited;
     * otherwise this returns. Nothing is asked for a `$timestamp` that is not a positive number. (A legacy page compared the other way round: it
     * answered 304 to a date NOT AFTER the change.)
     *
     * @param mixed $timestamp When the page last changed, in seconds since the epoch; anything but a positive number asks nothing
     */
    public function lastModifiedGatekeeper($timestamp)
    {
        // a page with no date (a record with no `updated` gives null or 0) has no change to compare with: it is always sent, as the legacy page did
        if (is_numeric($timestamp) && (int) $timestamp > 0) {
            $this->context->answerConditionally((int) $timestamp);
        }
    }

    /**
     * @param string $title what the refusal page is titled (the exception's message)
     */
    public function deniedContent($title = '')
    {
        $this->context->setStatus(403);

        throw new AccessDeniedHttpException((string) $title);
    }

    /**
     * Ends the page as not found: sets the status to 404 and throws what the controller turns into the site's 404 page.
     */
    public function noContent()
    {
        $this->context->setStatus(404);

        throw new NotFoundHttpException();
    }

    /**
     * Ends the page as gone: sets the status to 410 and throws what the controller turns into the response.
     */
    public function goneContent()
    {
        $this->context->setStatus(410);

        throw new GoneHttpException();
    }

    /**
     * Where a legacy page sends a `Location` header and exits, this throws a PageRedirect that the response is made from (the
     * template type, when it is not the default, carried in `_t`); `forward($location, false)`, which sends the header and goes
     * on, records the redirect on the context and returns, and the response carries it. An API request is not redirected: it
     * gets the JSON `{"location": ...}` (with the trace when `forward_trace` is set), as it got from the legacy page. The
     * session is closed first when the page ends, as `finishEarly()` did. A page that cannot forward (a POST, PUT or DELETE sent
     * as an XHR request) is ended all the same, by a PageEnded (an empty answer at the page's status), as the legacy page ended; with `$exit`
     * false it returns.
     */
    public function forward(string $location = '', bool $exit = true)
    {
        // The rule of a forward is the page renderer's, the one place it is written (the container's: a page does not own one)
        $redirect = Idno::container()->get(PageRenderer::class)->forward($this->context, $location, $exit, 302, debug_backtrace());
        if ($redirect === null) {
            // a script's POST, PUT or DELETE cannot be redirected: a forward that ends the page ends it all the same (what follows a refusal must not run)
            if ($exit) {
                throw new PageEnded();
            }

            return;
        }
        if ($exit) {
            $this->context->setRedirect(null);

            throw $redirect;
        }
        $this->context->setRedirect($redirect);
    }

    /**
     * A controller's exception is the kernel's to answer, not this page's.
     *
     * @param \Throwable $e The exception, which is thrown again
     */
    public function exception($e)
    {
        throw $e;
    }

    /**
     * Whether the request was made over HTTPS, by the rule `Page::isSSL()` follows (`TrustedProxies::isSecure()`: with
     * the `trusted_proxies` setting, the server's HTTPS variable or a trusted proxy's `X-Forwarded-Proto`; without it,
     * the HTTPS variable, port 443 or anyone's `X-Forwarded-Proto`), read from this page's request.
     */
    public function isSecure(): bool
    {
        return \Idno\Http\TrustedProxies::isSecure($this->context->request());
    }

    /**
     * Whether the request was for the `.md` form of a post's address.
     */
    public function markdownSuffixRequested(): bool
    {
        return $this->context->markdownSuffixRequested();
    }

    /**
     * Whether the visitor asked for Markdown: by the `.md` address, the `format` or `_t` field, or the `Accept` header.
     *
     * @return bool True when the answer should be Markdown
     */
    public function wantsMarkdown()
    {
        return MarkdownRequest::wanted(
            $this->context->markdownSuffixRequested(),
            $this->getInput('format'),
            $this->getInput('_t'),
            $this->context->request()->headers->get('Accept')
        );
    }

    /**
     * Records `Vary: Accept` for the response, once, because the answer depends on the `Accept` header.
     */
    public function sendVaryAccept()
    {
        // (once: a page that asks for the type and says so itself sends one line)
        foreach ($this->context->headers() as $name => $values) {
            if (strcasecmp($name, 'Vary') === 0 && in_array('Accept', $values, true)) {
                return;
            }
        }
        $this->context->addHeader('Vary', 'Accept', false);
    }

    /**
     * Draws the Markdown form of an entity and RETURNS it (a legacy page echoed it and exited): the headers of a Markdown
     * document are recorded on the context for the response.
     *
     * @return string|false false when the site has no `markdown` template type
     */
    public function drawMarkdown(Entity $object)
    {
        $template = Idno::site()->template();
        if (!$template->setTemplateType('markdown')) {
            return false;
        }
        $drawn = $template->__(['title' => $object->getTitle(), 'object' => $object, 'markdown_entity' => $object]);
        // The session's messages are used up, as drawPage() did
        $markdown = $drawn->drawPageWithoutSideEffects(false, 'shell', true);
        // The canonical link is for an answer of status 200: the response the controller returns decides, not the page's status
        foreach ($drawn->shellHeaders(200) as [$name, $value]) {
            if (ShellHeaders::replaces($name)) {
                $this->context->addHeader($name, $value);
            } else {
                $this->context->addHeaderOnSuccess($name, $value);
            }
        }

        return (string) $markdown;
    }

    // The router's dispatch (the legacy handlers' entry points). A controller is its own handler: none of these may run on a
    // page it serves, and they would read the process's request and send headers.

    /**
     * The router's entry points for a page (`head()` and the `get`, `post`, `put` and `delete` methods with their `_xhr` forms, and the
     * others below) are not available on a page a controller serves: each throws a `\LogicException`.
     */
    public function head_xhr()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function head()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function parseJSONPayload()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function get_xhr()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     *
     * @param array $params Unused
     */
    public function get($params = array())
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function post_xhr()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function post()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function options()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function put_xhr()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function put()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function delete_xhr()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function delete()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function webmention()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function flushBrowser()
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     *
     * @param mixed $object Unused
     */
    public function editRequestedEntity($object)
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     *
     * @param mixed $object Unused
     */
    public function editGatekeeper($object)
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     *
     * @param mixed $object Unused
     */
    public function deleteRequestedEntity($object)
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     *
     * @param mixed $object Unused
     */
    public function mayDeleteRequestedEntity($object): bool
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Not available on a page a controller serves: throws a `\LogicException`.
     */
    public function forwardAfterDelete(\Idno\Common\Entity $object)
    {
        $this->unavailable(__FUNCTION__);
    }

    /**
     * Throws the `\LogicException` for an entry point the controller replaces.
     */
    private function unavailable(string $method): never
    {
        throw new \LogicException('Page::' . $method . '() is not available on a page a controller serves: the controller answers, from the request.');
    }
}
