<?php

declare(strict_types=1);

namespace Idno\Http\Page;

use Idno\Kernel;
use Idno\Markdown\MarkdownRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Runs the page lifecycle for a controller marked as a site page (#[SitePage]): before the controller, what a legacy page did
 * before its handler (PageLifecycle: begin, the API and walled garden checks, enter), and on its response, the headers every
 * page sends and the ones the page asked for.
 *
 * The lifecycle needs the legacy application, so the listener takes it as a service closure and does nothing unless the
 * kernel booted the legacy application and the controller is a site page: every other request (the legacy catch-all, an
 * upgrade step, a fixture route, a kernel with no legacy application) never builds it.
 */
final class PageRequestListener
{
    /** The request attribute that marks an answer that is made before the page is served and so says nothing of the Accept header */
    private const NO_VARY = '_idno_page_no_vary';

    /**
     * Keeps the kernel and the way to build the page lifecycle, which is built only when a site page is served.
     *
     * @param \Closure(): PageLifecycle $lifecycle gives the page lifecycle, which needs the legacy application
     */
    public function __construct(
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        #[AutowireServiceClosure(PageLifecycle::class)]
        private readonly \Closure $lifecycle,
    )
    {
    }

    /**
     * Before the attribute listeners (`ControllerAttributesListener`, priority -10000 on `kernel.controller` and `kernel.controller_arguments`), where Symfony Security's `#[IsGranted]` is checked: a page is begun
     * before the security attributes of its controller are asked, as a legacy page was begun before its gatekeepers.
     */
    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 0)]
    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->kernel->legacyBooted()) {
            return;
        }
        $page = SitePage::of($event->getController());
        if ($page === null) {
            return;
        }
        // Caching is the page's own (`PageContext::setCaching()`, `ControllerPage::setNoCache()`), sent line by line in place of the session's.
        // Symfony's `#[Cache]` is not applied to a site page (the controller wrapper below is not given it, so its listener never runs),
        // so it is refused where a developer sees it: with debug on.
        if ($this->kernel->isDebug() && $event->getAttributes(Cache::class) !== []) {
            throw new \LogicException('#[Cache] is not applied to a site page: ask for caching with PageContext::setCaching() (or setNoCache()).');
        }
        $request = $event->getRequest();
        // An address nothing serves: the page is begun (`page/ready`), its template type is read from the request, and the controller answers the 404,
        // whatever the method. No walled garden, form token or page event of its own: there is no page to protect.
        if ($page->notFound) {
            $context = new PageContext($request, $page);
            $context->attachTo($request);
            $lifecycle = ($this->lifecycle)();
            try {
                $lifecycle->begin($context);
                $lifecycle->detectTemplateType($context);
            } catch (\Error $error) {
                throw new PageError($error);
            }

            return;
        }
        // A method the page did not declare never reaches it with another method's semantics: nothing is begun, no event fires.
        if (!$page->allows($request->getMethod())) {
            throw new MethodNotAllowedHttpException($page->allowedMethods());
        }
        $lifecycle = ($this->lifecycle)();
        // (a request routed by the legacy table carries the `.md` rule's answer, and its parameters are Toro's as the legacy page received them: the suffix is off only where the router routed the path without it, and stays in the argument of a pattern that takes anything after the id)
        $markdown = $request->attributes->get('_idno_legacy_routed') === true
            ? $request->attributes->get('_idno_markdown_suffix') === true
            : $page->markdownPermalink && in_array($request->getMethod(), ['GET', 'HEAD'], true) && self::takeOffMarkdownSuffix($request);
        $context = new PageContext($request, $page);
        $context->attachTo($request);
        $context->setMarkdownSuffix($markdown);
        // An \Error from a listener of a plugin (the page's own events fire in begin() and enter()) is answered as one from the controller is:
        // Symfony dispatches no exception event for an \Error, so it is carried as a PageError.
        try {
            // A page that authenticates its state-changing requests itself (never by the session): the request is nobody's from here on, in the legacy session
            // and in Symfony Security (`Session::beginStatelessRequest()` does both, for a kept shell's page too), before any event of the page fires.
            if ($page->changesStateWithoutFormToken($request->getMethod())) {
                $lifecycle->beginStatelessRequest($context);
            }
            $lifecycle->begin($context);

            // The legacy router refused an API request on an account page for every method, OPTIONS included. A refusal is Symfony
            // Security's, so the firewall answers it (the site's 403 page, or JSON for a caller that wants it, never cached).
            if ($lifecycle->refusesApiRequest($context)) {
                throw new AccessDeniedException();
            }
            if ($request->getMethod() === 'OPTIONS') {
                // What Page::options() answers: the page was begun (its events fired), nothing more.
                $event->setController(static fn (): Response => new Response('', 204, [
                    'Access-Control-Allow-Methods' => 'GET, POST, HEAD, OPTIONS, PUT, DELETE',
                    'Access-Control-Max-Age' => '86400',
                ]));

                return;
            }
            // The walled garden: what `publicGatekeeper()` did was `deniedContent()`, the site's own 403 page in the request's template type
            // (PageExceptionListener draws it), so it is the page's refusal and not Security's.
            if (!$lifecycle->mayView($context)) {
                // (refused before the page was served, as the router's gatekeeper refused before the page's handler ran: the answer has no `Vary`)
                $request->attributes->set(self::NO_VARY, true);

                throw new AccessDeniedHttpException();
            }
            $lifecycle->enter($context);
        } catch (\Error $error) {
            throw new PageError($error);
        }
    }

    /**
     * The request for the Markdown form of a permalink: the last parameter the route matched (the post's slug, its id) ends in `.md`, as the
     * legacy pattern of a permalink took it. The suffix is taken off, so the controller reads the same parameter whichever form is asked.
     */
    private static function takeOffMarkdownSuffix(Request $request): bool
    {
        $parameters = $request->attributes->get('_route_params');
        if (!is_array($parameters)) {
            return false;
        }
        foreach (array_reverse(array_keys($parameters)) as $name) {
            $name = (string) $name;
            if ($name === 'lead' || $name === 'slash' || str_starts_with($name, '_')) {
                continue;
            }
            $value = $parameters[$name];
            $stripped = is_string($value) ? MarkdownRequest::pathWithoutSuffix($value) : null;
            if ($stripped === null) {
                return false;
            }
            $parameters[$name] = $stripped;
            $request->attributes->set('_route_params', $parameters);
            $request->attributes->set($name, $stripped);

            return true;
        }

        return false;
    }

    /**
     * An \Error the controller of a site page throws is turned into a PageError, which PageExceptionListener answers as it answers an
     * exception: Symfony dispatches no exception event for an \Error. This runs after Symfony's attribute listeners (#[IsGranted], at
     * priority -10000, which read the controller's own arguments), so the controller is replaced, with the attributes it had (the phases after this one, the response's, read
     * them) except #[Cache], which a site page does not take (see onController), and the arguments are passed on as they were resolved.
     */
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10100)]
    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->kernel->legacyBooted() || !PageContext::has($event->getRequest())) {
            return;
        }
        $controller = $event->getController();
        $event->setController(static function (mixed ...$arguments) use ($controller): mixed {
            try {
                return $controller(...$arguments);
            } catch (\Error $error) {
                throw new PageError($error);
            }
        }, array_values(array_filter($event->getAttributes('*'), static fn (object $attribute): bool => !$attribute instanceof Cache)));
    }

    // Before Idno\Legacy\LegacyHeaderReconciler (priority 8), which works on the response this leaves
    /**
     * Adds to a site page's response the headers every page sends and the ones the page asked for, and says the answer depends on `Accept` for a post's permalink.
     */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 16)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->kernel->legacyBooted() || !PageContext::has($request)) {
            return;
        }
        $context = PageContext::of($request);
        $response = $event->getResponse();
        // A permalink's answer depends on the Accept header (the HTML or the Markdown form): every answer of it says so, a refusal and a HEAD too. The answer to
        // OPTIONS, which lists the methods and depends on nothing in the request, does not (the legacy page's never did), and nor does the refusal of a visitor
        // of a private site, which was made before the page was served.
        if ($context->page()->markdownPermalink && $request->getMethod() !== 'OPTIONS' && $request->attributes->get(self::NO_VARY) !== true) {
            $response->setVary('Accept', false);
        }
        foreach (($this->lifecycle)()->standardHeaders() as $name => $value) {
            $response->headers->set($name, $value);
        }
        // (the caching the page asked for is not set here: it is sent line by line, in place of PHP's, by Idno\Legacy\LegacyHeaderReconciler)
        // (what the page said of `Vary` came before what a draw or a controller added, as the lines of a legacy page are in the order they were sent)
        $own = array_key_exists('Vary', $context->headers()) ? $response->headers->all('Vary') : [];
        if ($own !== []) {
            $response->headers->remove('Vary');
        }
        $context->applyTo($response);
        foreach ($own as $line) {
            $response->headers->set('Vary', $line, false);
        }
        // (one `Vary: Accept`, whichever of the page's own and the permalink rule above said it)
        $kept = [];
        $said = false;
        foreach ($response->headers->all('Vary') as $line) {
            if (strcasecmp(trim($line), 'Accept') === 0) {
                if ($said) {
                    continue;
                }
                $said = true;
            }
            $kept[] = $line;
        }
        if (count($kept) !== count($response->headers->all('Vary'))) {
            $response->headers->set('Vary', $kept);
        }
        // A forward the page made and went on from (`forward($location, false)`): the header is sent with whatever the page answers
        $redirect = $context->redirect();
        if ($redirect !== null) {
            if ($redirect->body !== null) {
                $response->setContent($redirect->body . (string) $response->getContent());
                if ($redirect->contentType() !== null) {
                    $response->headers->set('Content-Type', $redirect->contentType());
                }
            } else {
                $response->headers->set('Location', $redirect->location);
                if ($response->getStatusCode() === 200) {
                    $response->setStatusCode(PageRedirect::statusWithLocation($redirect->status));
                }
            }
        }
        // The length is of the whole body, so it is worked out last, after a forward's body is put before the page's: for a page the
        // renderer drew (it set the length of its own body, which is then too short) and for work after the response, where a legacy
        // page sent `Connection: close` and the length before it worked, so that a server that only flushes (`php -S`, mod_php) lets go
        // of the client; FPM lets go in `Response::send()`.
        if (($context->afterResponseWork() !== [] || $response->headers->has('Content-Length')) && !$response instanceof StreamedResponse && !$response instanceof BinaryFileResponse) {
            if ($context->afterResponseWork() !== []) {
                $response->headers->set('Connection', 'close');
            }
            $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
        }
    }

    /**
     * Where a legacy page forwarded and exited, a controller's page throws a PageRedirect: the response is the redirect (or, for
     * an API request, the JSON the page echoed); where it sent a 304 and exited, a PageNotModified: the response is the 304. The headers and
     * caching the page asked for are added on the way out.
     */
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $redirect = $event->getThrowable();
        if (!$event->isMainRequest()) {
            return;
        }
        // Where a legacy page sent `304 Not Modified` and exited, the page throws PageNotModified: that is the answer (the response listeners give it
        // the headers of any answer), logged as nothing and reported as nothing
        if ($redirect instanceof PageNotModified) {
            $event->allowCustomResponseCode();
            $event->setResponse($redirect->toResponse());

            return;
        }
        // Where a legacy page ended at a forward that could not redirect (a script's POST, PUT or DELETE), the page throws PageEnded: an empty answer at
        // the page's status
        if ($redirect instanceof PageEnded) {
            $event->allowCustomResponseCode();
            $event->setResponse(PageEnded::response(PageContext::has($event->getRequest()) ? PageContext::of($event->getRequest())->status() : 200));

            return;
        }
        if (!$redirect instanceof PageRedirect) {
            return;
        }
        $response = $redirect->toResponse();
        // A 200 (the JSON an API request gets, the empty answer of work after the response) is not a redirect: without this the
        // kernel makes a 500 of any 2xx a listener sets for an exception that is not an HTTP one.
        $event->allowCustomResponseCode();
        $event->setResponse($response);
        // The forward that ends the page is the one that counts, over one it made and went on from (a legacy page's second
        // `Location` header replaced the first)
        if (PageContext::has($event->getRequest())) {
            PageContext::of($event->getRequest())->setRedirect(null);
        }
    }

    /**
     * The work a page asked to be done after the visitor has the answer (`AfterResponse::run()`), with no time limit; a failure is
     * reported and never raised. It runs on `kernel.terminate`, which `index.php` calls after sending the response when the
     * page returned (a controller page never exits): a page that exits skips it, so work that must happen lives in the handler or here
     * only for a page a controller serves.
     */
    #[AsEventListener(event: KernelEvents::TERMINATE, priority: 0)]
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (!PageContext::has($request) || PageContext::of($request)->afterResponseWork() === []) {
            return;
        }
        ignore_user_abort(true);
        set_time_limit(0);
        // Under FPM the client was let go in Response::send(); this is for any other SAPI, and does nothing under the CLI
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        flush();
        foreach (PageContext::of($request)->afterResponseWork() as $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                ($this->lifecycle)()->reportException($e);
            }
        }
    }
}
