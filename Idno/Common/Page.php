<?php

    /**
     * Legacy page file header; the class below describes the page itself.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    use Idno\Entities\User;

    /**
     * The old way to write a page: one class that answers the requests to one or more addresses, and prints its own
     * answer. Pages written this way are still served, but new pages are controllers marked `#[SitePage]`.
     *
     * A page extends this class and overrides the handlers for the request methods it answers:
     *
     * - getContent(): prints the page (GET)
     * - postContent(): handles a submitted form (POST), which must carry a valid form token unless the request is a signed API request
     * - putContent() and deleteContent(): the same for PUT and DELETE
     * - webmentionContent(): handles a webmention sent to the page
     *
     * A handler that is not overridden answers 501. Do not override get(), post(), put() or delete(): they check
     * the form token, trigger the `page/*` events and call the handlers above. Inside a handler, read the request with
     * getInput(), refuse a visitor with the gatekeeper methods (gatekeeper(), adminGatekeeper() and so on, which end the
     * request with a 403 page), and send the browser on with forward().
     *
     * init() does the per-request set-up (headers, template type, the `page/ready` event).
     *
     * @deprecated A page that extends this class still works, but new pages are controllers marked `#[SitePage]`.
     *             See docs/developers/plugins/upgrading.md for how to move one.
     */
    abstract class Page extends \Idno\Common\Component
    {

        /** @var bool Whether this page may forward to other pages. True by default; an XHR write turns it off. */
        private $forward = true;

        /** @var array<string, \Idno\Http\Page\Upload[]> files code attached to this request, by field name */
        protected array $attachedUploads = [];

        /** @var string The address the request came from (the Referer header), empty when there was none */
        private $referrer = '';

        /** @var array Values parsed from a JSON request body or `json` field, and values set with setInput() */
        private $data = [];

        /** @var int The response code that will be sent back. Change it with setResponse() */
        private $response = 200;

        /** @var array What the address's regular expression captured, in order. Set before a handler runs */
        public $arguments = [];

        /** @var bool Is this the canonical permalink page for an object? Change it with setPermalink() */
        private $isPermalinkPage = false;

        /** @var \Idno\Common\Entity|null The entity this page is about, if any, kept so shell templates can read it */
        private $entity = null;

        /** @var bool Is this an XmlHTTPRequest (AJAX) call? */
        public $xhr = false;

        /** @var \Idno\Entities\User|false Whose page this is, when a handler said (the owner of a profile, say) */
        private $owner = false;

        /** @var array<string, array<string, string>> Page assets that plugins register (javascript, css and so on), by class and name */
        private $assets = array();

        /**
         * The name of the page class this page stands for: what the page's body class is made from (and what the controller
         * wiring gives `page/get` as its `page_class`; a legacy page's event carries `get_called_class()`, the same for a page that
         * is its own class). A page a controller serves says which legacy page it replaces.
         *
         * @return string The fully qualified name of the page class
         */
        function pageClassName(): string
        {
            return static::class;
        }

        /**
         * Sets the page up for the request: sends the identifying headers, switches to the template type the request
         * asked for with `_t` (when the site has it), makes this the current page, installs an exception handler that
         * draws the 500 page, and triggers the `page/ready` event.
         */
        function init()
        {
            if (!defined('IDNO_UNIT_TEST')) { // Don't do header stuff in unit tests
                header('X-Powered-By: https://idno.co');
                header('X-Clacks-Overhead: GNU Terry Pratchett');
                header('X-Idno-Build-Fingerprint: ' . \Idno\Core\TokenProvider::truncateToken(\Idno\Core\Version::fingerprint()));
            }
            if ($template = $this->getInput('_t')) {
                if (is_string($template)) {
                    $template = \Idno\Templating\TypeChain::requested($template);
                }
                if (is_string($template) && \Idno\Templating\TypeChain::requestable($template) && \Idno\Core\Idno::site()->template()->templateTypeExists($template)) {
                    \Idno\Core\Idno::site()->template()->setTemplateType($template);
                }
            }
            \Idno\Core\Idno::site()->setCurrentPage($this);

            // Set referrer, and ensure it's not blank
            $this->referrer = $_SERVER['HTTP_REFERER']??'';
            $_SERVER['HTTP_REFERER'] = $_SERVER['HTTP_REFERER']??''; // Ensure that the $_SERVER['HTTP_REFERER'] is never blank

            // Default exception handler
            set_exception_handler(
                function ($exception) {
                    $page = \Idno\Core\Idno::site()->currentPage();
                    if (!empty($page)) {
                        $page->exception($exception);

                    } else {
                        \Idno\Core\site()->logging()->error($exception->getMessage());
                    }

                }
            );

            \Idno\Core\Idno::site()->embedded();

            // Trigger an event when a page is initialised, and currentPage is available
            \Idno\Core\Idno::site()->events()->triggerEvent('page/ready');
        }

        /**
         * Retrieves a value of the request, whatever it is: a text, or an array when the request sent one. Values set with
         * setInput() and fields of a JSON body count too, but a real request field takes precedence. Use getTextInput() when
         * you expect text.
         *
         * @param  string   $name    Name of the input variable
         * @param  mixed    $default A default return value if no value specified (default: null)
         * @param  callable $filter  An optional function($name, $value) that returns the filtered value. It is applied only
         *                           to a value that did not come from the request's own fields.
         * @return mixed The value, the default, or null when there is neither (or the name is empty)
         */
        function getInput($name, $default = null, callable $filter = null)
        {
            if (!empty($name)) {
                $value = null;
                $request = \Idno\Core\Input::getInput($name, $default, $filter);
                if ($request !== null) {
                    $value = $request;
                } else if (isset($this->data[$name])) {
                    $value = $this->data[$name];
                }
                if (($value===null) && ($default!==null)) {
                    $value = $default;
                }
                if (!$value!==null) {
                    if (isset($filter) && is_callable($filter) && empty($request)) {
                        $value = call_user_func($filter, $name, $value);
                    }

                    // TODO, we may want to add some sort of system wide default filter for when $filter is null

                    return $value;
                }
            }

            return null;
        }

        /**
         * Retrieves an input value that is meant to be one text: a name, an address, a code, a
         * password, a search query.
         *
         * A request can send any field as an array (name[]=x, name[$gt]=x, an object in a JSON
         * body). getInput() hands that on as it is, and code that expects a text then fails on
         * it, or passes it to a query, where an array is a condition and not a value. This
         * gives the text, and the default for a field that is missing or is no text. Use it
         * for every value that goes to a finder (User::getByEmail(), Entity::getByID() ...) or
         * to a function that takes a string.
         *
         * @param  string $name    Name of the input variable
         * @param  string $default What a missing field, or one that is no text, gives (default: an empty string)
         * @return string The input value as text, or $default when the field is missing or is not text
         */
        function getTextInput($name, $default = '')
        {
            return \Idno\Core\Input::text($this->getInput($name), $default);
        }

        /**
         * Handles an exception nothing else caught: answers 500, logs it as critical, counts it, sends an alert and draws the
         * 500 page, then ends the request.
         *
         * @param \Throwable $e The exception that nothing caught
         */
        function exception($e)
        {
            $this->setResponse(500);
            http_response_code($this->response);

            \Idno\Core\Idno::site()->logging()->critical($e->getMessage() . " [".$e->getFile().":".$e->getLine()."]");

            $stats = \Idno\Core\Idno::site()->statistics();
            if (!empty($stats)) {
                $stats->increment("error.exception");
            }

            try {
                \Idno\Core\Logging::oopsAlert($e->getMessage() . " [".$e->getFile().":".$e->getLine()."]", get_class($e));
            } catch (Exception $ex) {
                error_log($ex->getMessage());
            }

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->__(array('exception' => $e))->draw('pages/500'), 'title' => 'Exception'))->drawPage();
            exit;
        }

        /**
         * Sets the response code for the page, and sends it at once.
         *
         * @param int $code An HTTP status code such as 404
         */
        function setResponse(int $code)
        {
            $code           = (int)$code;
            $this->response = $code;
            http_response_code($this->response);
        }

        /**
         * The response code the page has set (200 until a handler changes it).
         *
         * @return int The HTTP response code
         */
        function response():int
        {
            return $this->response;
        }

        /**
         * Handles an XHR HEAD request: marks the page as XHR and answers it as head() does.
         */
        function head_xhr()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }
            $this->xhr = true;

            $this->head();
        }

        /**
         * Handles a HEAD request: runs getContent() so that every header is the one a GET would send, and the web server
         * drops the body. The `page/head` event is triggered first.
         */
        function head()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $this->parseJSONPayload();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('page/head', array('page_class' => get_called_class(), 'arguments' => $arguments));

            // Triggering GET content to call all the appropriate headers (web server should truncate the head request from body).
            // This is the only way we can generate accurate expires and content length etc, but could be done more efficiently
            $this->getContent();

            //if (http_response_code() != 200)
            http_response_code($this->response);
        }

        /**
         * Looks for a JSON payload in the request (a `json` field, or the body of any request that is not a GET) and
         * merges what it finds into the page's data, so getInput() can read it. A body that is not valid JSON is ignored.
         */
        function parseJSONPayload()
        {

            // First, let's see if we've been sent anything in form input
            if (!empty($_REQUEST['json'])) {
                $json = trim($_REQUEST['json']);
                $json = str_replace('[]"', '"', $json); // Fake PHP's array conversion
                if ($parsed = @json_decode($json, true)) {
                    $this->data = array_merge($parsed, $this->data());
                }
            }

            if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] != 'GET') {
                $body = @file_get_contents('php://input');
                $body = trim($body);
                $body = str_replace('[]"', '"', $body); // Fake PHP's array conversion

                if (!empty($body)) {
                    if ($parsed = @json_decode($body, true)) {
                        $this->data = array_merge($parsed, $this->data());
                    }
                }
            }

        }

        /**
         * The values the address's regular expression captured, by position. Returned by reference.
         *
         * @return array<int, string> The captured values, in the order the expression captured them
         */
        function &arguments() : array
        {
            return $this->arguments;
        }

        /**
         * The values read from a JSON payload or set with setInput(), by name. Returned by reference.
         *
         * @return array<string, mixed> The payload and set input values, keyed by name
         */
        function &data() : array
        {
            return $this->data;
        }

        /**
         * Is this an XHR (script-made) request?
         *
         * @return bool True when the request is an XHR request, false when it is not
         */
        function xhr(): bool
        {
            return $this->xhr;
        }

        /**
         * Handles a GET request. Override it to print the page. The default answers 501 (not implemented).
         */
        function getContent()
        {
            $this->setResponse(501);
        }

        /**
         * Handles an XHR GET request: marks the page as XHR, picks the template type the request asks for, and then
         * answers it as get() does.
         */
        function get_xhr()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }
            $this->xhr = true;
            $this->get();
        }

        /**
         * Handles a GET request: applies the site's visitor rules (a private site asks for a sign-in), triggers the
         * `page/head` and `page/get` events, and calls getContent(). Override getContent(), not this.
         *
         * @param array $params Not used
         */
        function get($params = array())
        {

            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $this->parseJSONPayload();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('page/head', array('page' => $this));
            \Idno\Core\Idno::site()->events()->triggerEvent('page/get', array('page_class' => get_called_class(), 'arguments' => $arguments));

            $this->getContent();

            if (http_response_code() != 200) {
                http_response_code($this->response);
            }
        }

        /**
         * Handles an XHR POST request: marks the page as XHR (which cannot be redirected) and answers it as post() does.
         */
        function post_xhr()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }
            $this->xhr     = true;
            $this->forward = false;
            $this->post();
        }

        /**
         * Handles a POST request: triggers the `page/post` event, then calls postContent() when the request carries a valid
         * form token or is a signed API request. A request PHP threw away for being larger than `post_max_size` is
         * answered with a message (413 and JSON for the API) and postContent() is not called. A request with no valid
         * token gets an "Invalid token." message and postContent() is not called.
         *
         * An API request is answered with JSON: the value postContent() returned, or a 400 when it returned null or false.
         * Any other request is sent on with forward(). Override postContent(), not this.
         */
        function post()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('page/head', array('page' => $this));
            \Idno\Core\Idno::site()->events()->triggerEvent('page/post', array('page_class' => get_called_class(), 'arguments' => $arguments));

            // PHP threw the whole body away (post_max_size), form token included: say that, rather than "Invalid token.", and act on nothing,
            // for a signed API request too (it is answered 413 with JSON, a browser is sent back to its form with the message)
            $too_large = \Idno\Core\Upload::requestWasTooLarge();

            if ($too_large) {

                \Idno\Core\Idno::site()->logging()->warning('A POST of ' . (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) . ' bytes was larger than post_max_size and was discarded by PHP.');
                if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {
                    $this->setResponse(413);
                    header('Content-Type: application/json');
                    echo \Idno\Core\Upload::requestTooLargeJson();

                    return;
                }
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Upload::requestTooLargeMessage());
                // back to the form it came from (this site's address when the referrer names none, or another site)
                $this->forward(\Idno\Http\RedirectTarget::sanitize((string) ($_SERVER['HTTP_REFERER'] ?? ''), \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL()), empty($this->xhr));
            } else if (\Idno\Core\Idno::site()->session()->isAPIRequest() || \Idno\Core\Idno::site()->actions()->validateToken($this->currentUrl(), false) || \Idno\Core\Idno::site()->actions()->validateToken('', false)) {
                $this->parseJSONPayload();
                $return = $this->postContent();
            } else {

                \Idno\Core\Idno::site()->logging()->error(\Idno\Core\Idno::site()->language()->_('Invalid token.'));
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Invalid token.'));
            }

            if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {

                // If postContent hasn't forwarded itself, and returns null, then balance of probabilities is something went wrong.
                // Either way, it's not safe to forward to the site root since this spits back json encoded front page and a 200 response.
                // API currently doesn't explicitly handle this situation (bad), but we don't want to forward (worse). Some plugins will still
                // forward to / in some situations, these will need rewriting.
                if ($return === null) {
                    if (http_response_code() == 200) {
                        $this->setResponse(400);
                    }

                    // Say something, if nothing has been said
                    $messages = \Idno\Core\Idno::site()->session()->getMessages();
                    if (empty($messages)) {
                        \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_("Something went wrong."));
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->drawPage();

                } else {
                    // We have a return value, and response hasn't been explicitly set. Assume false is error, everything else is ok
                    if (($return === false) && (http_response_code() == 200)) {
                        $this->setResponse(400);
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->__(['result' => $return])->drawPage();
                }
            } else {
                $this->forward('', empty($this->xhr)); // If we haven't forwarded yet, do so (if we can): a script's request, which cannot forward, is not ended here
            }

            //if (http_response_code() != 200) {
            http_response_code($this->response);
            //}
        }

        /**
         * Handles a POST request. Override it to handle a submitted form. By the time it runs, the form token has been
         * checked. The default answers 501.
         *
         * @return mixed For an API request, the value to answer with (null or false means the request failed)
         */
        function postContent()
        {
            $this->setResponse(501);
        }

        /**
         * Handles an OPTIONS request (mostly for CORS): lists the methods allowed, says the answer may be kept for a day, and
         * answers 204.
         */
        function options()
        {

            header(
                'Access-Control-Allow-Methods: ' . implode(
                    ', ', [
                    'GET',
                    'POST',
                    'HEAD',
                    'OPTIONS',
                    'PUT',
                    'DELETE'
                    ]
                )
            );

            header('Access-Control-Max-Age: 86400');

            http_response_code(204);
        }

        /**
         * The address the request came from (the Referer header), or an empty string. The browser sends it, so it is not to be trusted.
         *
         * @return string The Referer header the request sent when the page was set up, or an empty string when it sent none
         */
        function referrer() : string
        {
            return $this->referrer;
        }

        /**
         * Moves the browser on after a post was deleted: back to the page the request came from (through RedirectTarget::sanitize()),
         * unless that page was the post itself (its address, its edit page or its delete page), which no longer exists; then, for a
         * draft, to the member's drafts; otherwise home.
         *
         * @param \Idno\Common\Entity $object The post that was deleted
         */
        function forwardAfterDelete(\Idno\Common\Entity $object)
        {
            $site     = \Idno\Core\Idno::site()->config();
            $referrer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

            if ($referrer !== '') {
                $path = rtrim((string) parse_url($referrer, PHP_URL_PATH), '/');
                $gone = false;
                foreach ([$object->getURL(), $object->getEditURL(), $object->getDeleteURL()] as $address) {
                    $own = rtrim((string) parse_url((string) $address, PHP_URL_PATH), '/');
                    if ($own !== '' && ($path === $own || strpos($path, $own . '/') === 0)) {
                        $gone = true;
                    }
                }
                if (!$gone) {
                    $this->forward(\Idno\Http\RedirectTarget::sanitize($referrer, $site->getDisplayURL(), $site->getURL()));
                }
            }

            if ($object->getPublishStatus() === 'draft') {
                $this->forward($site->getDisplayURL() . 'drafts/');
            }

            $this->forward();
        }

        /**
         * If this page is allowed to forward, send a header to move
         * the browser on. A POST, PUT or DELETE a script sends (an XHR request) cannot be redirected, so no header is sent; but a
         * handler forwards to refuse and to finish, and must not go on, so such a request ENDS here (the session closed, the status
         * the page set, no body) when `$exit` is true, as a request that is redirected does.
         *
         * An API request is not redirected: it is answered with a JSON body holding the location. The chosen template type
         * is carried over to the new address. Pass an address built from user input through RedirectTarget::sanitize() first.
         *
         * @param string $location Where to send the browser (eg "/foo/bar"), or empty for the site's home page
         * @param bool   $exit     If set to true (which it is by default), execution finishes once the header is sent.
         */
        function forward(string $location = '', bool $exit = true)
        {
            if (empty($this->forward) && $exit && !empty($this->xhr)) {
                \Idno\Core\Idno::site()->session()->finishEarly();
                exit;
            }
            if (empty($location)) {
                $location = \Idno\Core\Idno::site()->config()->getDisplayURL();
            }
            if (!empty($this->forward)) {
                if (\Idno\Core\Idno::site()->template()->getTemplateType() != 'default') {
                    $location = \Idno\Core\Idno::site()->template()->getURLWithVar('_t', \Idno\Core\Idno::site()->template()->getTemplateType(), $location);
                }
                if ($exit) {
                    \Idno\Core\Idno::site()->session()->finishEarly();
                }

                /*
                 * TODO: find a more granular way to do this. But some Idno functions depend on
                 * redirection to other sites.

                if (!Entity::isLocalUUID($location)) {
                    throw new \RuntimeException(\Idno\Core\Idno::site()->language()->_('Attempted to redirect page to a non local URL.'));
                }
                */

                $call_trace = null;
                $config = \Idno\Core\Idno::site()->config();
                if (!empty($config->forward_trace) && $config->forward_trace) {

                    $trace = debug_backtrace();
                    if (!empty($trace[1])) {

                        $call_trace = "";

                        if (!empty($trace[0])) {
                            $call_trace .= "Forward at {$trace[0]['file']}:{$trace[0]['line']}";
                        }

                        if (!empty($trace[1])) {
                            $trace_file = 'UNKNOWN';
                            if (!empty($trace[1]['file'])) {
                                $trace_file = $trace[1]['file'];
                            }
                            $trace_line = 'xxx';
                            if (!empty($trace[1]['line'])) {
                                $trace_line = $trace[1]['line'];
                            }

                            $call_trace .= ", called by {$trace[1]['function']} in {$trace_file}:{$trace_line}";
                        }

                        $log = \Idno\Core\Idno::site()->logging();
                        if (!empty($log)) {
                            $log->debug($call_trace);
                        }
                    }
                }

                if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {
                    $location = [
                        'location' => $location
                    ];
                    if (!empty($call_trace)) {
                        $location['trace'] = $call_trace;
                    }
                    echo json_encode($location);
                } elseif (!\Idno\Core\Idno::site()->session()->isAPIRequest() || $this->response == 200) {
                    if (!empty($call_trace)) {
                        header('X-Idno-Forward-Trace: ' . $call_trace);
                    }
                    header('Location: ' . $location);
                }

                if ($exit) {
                    exit;
                }
            }
        }

        /**
         * Sends the browser to the sign-in page, which sends it back to `$fwd` afterwards.
         *
         * @param  string $fwd    Where to go once signed in
         * @param  bool   $string If set to true, returns the sign-in address instead of forwarding
         * @return string|null The address when `$string` is true, otherwise nothing
         */
        function forwardToLogin($fwd = '', $string = false)
        {
            $url = \Idno\Core\Idno::site()->config()->getDisplayURL() . 'session/login/?fwd=' . \Idno\Core\Webservice::encodeValue($fwd);
            if ($string) {
                return $url;
            }
            $this->forward($url);
        }

        /**
         * Handles an XHR PUT request: marks the page as XHR (which cannot be redirected) and answers it as put() does.
         */
        function put_xhr()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }
            $this->xhr     = true;
            $this->forward = false;
            $this->put();
        }

        /**
         * What a PUT or a DELETE with no valid form token does: the site's 403 page (it says the page timed out). It is a refusal, not a failure of the page:
         * a stranger can send it, so it is neither reported nor mailed to the administrator.
         */
        protected function refuseWithoutToken()
        {
            $this->deniedContent(\Idno\Core\Idno::site()->language()->_('The page you were on timed out.'));
        }

        /**
         * Handles a PUT request: triggers the `page/put` event, then calls putContent() when the request carries a valid
         * form token or is a signed API request. Without one the 403 page is drawn.
         * Answered as post() answers. Override putContent(), not this.
         */
        function put()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('page/head', array('page' => $this));
            \Idno\Core\Idno::site()->events()->triggerEvent('page/put', array('page_class' => get_called_class(), 'arguments' => $arguments));

            if (\Idno\Core\Idno::site()->session()->isAPIRequest() || \Idno\Core\Idno::site()->actions()->validateToken($this->currentUrl(), false) || \Idno\Core\Idno::site()->actions()->validateToken('', false)) {
                $this->parseJSONPayload();
                $return = $this->putContent();
            } else {
                $this->refuseWithoutToken();
            }

            if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {

                // Ensure we always get a meaningful response from the api
                if ($return === null) {
                    if (http_response_code() == 200) {
                        $this->setResponse(400);
                    }

                    // Say something, if nothing has been said
                    $messages = \Idno\Core\Idno::site()->session()->getMessages();
                    if (empty($messages)) {
                        \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_("Couldn't say anything about execution, probably something went wrong"));
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->drawPage();

                } else {
                    // We have a return value, and response hasn't been explicitly set. Assume false is error, everything else is ok
                    if (($return === false) && (http_response_code() == 200)) {
                        $this->setResponse(400);
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->__(['result' => $return])->drawPage();
                }

            } else {
                $this->forward('', empty($this->xhr)); // If we haven't forwarded yet, do so (if we can): a script's request, which cannot forward, is not ended here
            }

            if (http_response_code() != 200) {
                http_response_code($this->response);
            }
        }

        /**
         * Handles a PUT request. Override it to answer one. The default answers 501.
         *
         * @return mixed For an API request, the value to answer with (null or false means the request failed)
         */
        function putContent()
        {
            $this->setResponse(501);
        }

        /**
         * Handles an XHR DELETE request: marks the page as XHR (which cannot be redirected) and answers it as delete() does.
         */
        function delete_xhr()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }
            $this->xhr     = true;
            $this->forward = false;
            $this->delete();
        }

        /**
         * Handles a DELETE request: triggers the `page/delete` event, then calls deleteContent() when the request carries a
         * valid form token or is a signed API request. Without one the 403 page is drawn.
         * Answered as post() answers. Override deleteContent(), not this.
         */
        function delete()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $arguments = func_get_args();
            if (!empty($arguments)) {
                $this->arguments = $arguments;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('page/head', array('page' => $this));
            \Idno\Core\Idno::site()->events()->triggerEvent('page/delete', array('page_class' => get_called_class(), 'arguments' => $arguments));

            if (\Idno\Core\Idno::site()->session()->isAPIRequest() || \Idno\Core\Idno::site()->actions()->validateToken($this->currentUrl(), false) || \Idno\Core\Idno::site()->actions()->validateToken('', false)) {
                $this->parseJSONPayload();
                $return = $this->deleteContent();
            } else {
                $this->refuseWithoutToken();
            }

            if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {

                // Ensure we always get a meaningful response from the api
                if ($return === null) {
                    if (http_response_code() == 200) {
                        $this->setResponse(400);
                    }

                    // Say something, if nothing has been said
                    $messages = \Idno\Core\Idno::site()->session()->getMessages();
                    if (empty($messages)) {
                        \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_("Couldn't say anything about execution, probably something went wrong"));
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->drawPage();

                } else {
                    // We have a return value, and response hasn't been explicitly set. Assume false is error, everything else is ok
                    if (($return === false) && (http_response_code() == 200)) {
                        $this->setResponse(400);
                    }

                    $t = \Idno\Core\Idno::site()->template();
                    echo $t->__(['result' => $return])->drawPage();
                }

            } else {
                $this->forward('', empty($this->xhr)); // If we haven't forwarded yet, do so (if we can): a script's request, which cannot forward, is not ended here
            }

            if (http_response_code() != 200) {
                http_response_code($this->response);
            }
        }

        /**
         * Handles a DELETE request. Override it to answer one. The default answers 501.
         *
         * @return mixed For an API request, the value to answer with (null or false means the request failed)
         */
        function deleteContent()
        {
            $this->setResponse(501);
        }

        /**
         * Handles a webmention sent to the page: applies the site's visitor rules and turns forwarding off. The mention
         * itself is processed elsewhere and offered to webmentionContent().
         */
        function webmention()
        {
            \Idno\Core\Idno::site()->session()->publicGatekeeper();

            \Idno\Core\Idno::site()->template()->autodetectTemplateType();

            $this->forward = false;
            //$this->webmentionContent();
        }

        /**
         * Called when there's been a successful webmention call to the given page.
         * To be extended by developers: the default accepts nothing.
         *
         * @param  string $source          The source URL (i.e., third-party site URL)
         * @param  string $target          The target URL (i.e., this page)
         * @param  array  $source_response The Webservice response from fetching the source page
         * @param  array  $source_mf2      The full, parsed Microformats 2 content of the source URL
         * @return bool true if this page accepts webmentions
         */
        function webmentionContent($source, $target, $source_response, $source_mf2)
        {
            return false;
        }

        /**
         * Answers that the content used to exist and is gone for good: sets 410, draws the 410 page and ends the request.
         */
        function goneContent()
        {
            $this->setResponse(410);
            http_response_code($this->response);

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/410'), 'title' => \Idno\Core\Idno::site()->language()->_('This content isn\'t here.')))->drawPage();
            exit;
        }

        /**
         * Answers that there is nothing at this address: sets 404, draws the 404 page and ends the request.
         */
        function noContent()
        {
            $this->setResponse(404);
            http_response_code($this->response);

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/404'), 'title' => \Idno\Core\Idno::site()->language()->_('This page can\'t be found.')))->drawPage();
            exit;
        }

        /**
         * Sends what has been printed so far and closes the connection, so the browser is done while the page goes on
         * working in the background.
         */
        function flushBrowser()
        {
            header('Connection: close');
            header('Content-length: ' . (string)ob_get_length());

            @ob_end_flush();            // Return output to the browser
            @ob_end_clean();
            @flush();
        }

        /**
         * Placed in pages to ensure that a user is logged in and able
         * to create content. Answers with the 403 page and ends the request when they cannot.
         */
        function createGatekeeper()
        {
            if (!\Idno\Core\Idno::site()->canWrite()) {
                $this->deniedContent();
            }
            $this->gatekeeper();
        }

        /**
         * Answers that the visitor may not see this: sets 403, draws the 403 page and ends the request.
         *
         * @param string $title The page's title (optional)
         */
        function deniedContent($title = '')
        {
            $this->setResponse(403);
            http_response_code($this->response);

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/403'), 'title' => $title))->drawPage();
            exit;
        }

        /**
         * Ensure this can only be called via xhr. Anything else gets the 403 page.
         */
        function xhrGatekeeper()
        {
            if (!$this->xhr) {
                $this->deniedContent();
            }
        }

        /**
         * Ensure that the request carries a valid form token for this address (the query string is ignored).
         * Anything else gets the 403 page. This is useful for API endpoints.
         */
        function tokenGatekeeper()
        {
            $url = $this->currentUrl();
            $bits = explode('?', $url);
            $url = $bits[0];
            if (!\Idno\Core\Idno::site()->actions()->validateToken($url, false)) {
                $this->deniedContent();
            }
        }

        /**
         * Placed in pages to ensure that only logged-in users can
         * get at them. Anyone else gets the 403 page and the request ends.
         */
        function gatekeeper()
        {
            if (!\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                $this->deniedContent();
            }
        }

        /**
         * Placed in pages to ensure that only logged-out users can
         * get at them (a sign-in page, say). A signed-in member gets the 403 page and the request ends.
         */
        function reverseGatekeeper()
        {
            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                $this->deniedContent();
            }
        }

        /**
         * Placed in pages to ensure that only logged-in site administrators can
         * get at them. Anyone else gets the 403 page and the request ends.
         */
        function adminGatekeeper()
        {
            $ok = false;
            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                if (\Idno\Core\Idno::site()->session()->currentUser()->isAdmin()) {
                    $ok = true;
                }
            }
            if (!$ok) {
                $this->deniedContent();
            }
        }

        /**
         * For a page that writes to an entity from the request: nothing that has a side effect (a file stored, an address fetched, a post
         * announced) happens before this has been passed. A visitor is refused, a post the requester may not read is answered as a missing one is
         * (false: the caller ends there), and a requester who may not edit it is refused.
         *
         * @param \Idno\Common\Entity|false|null $object what the lookup found
         * @return bool whether the caller may go on
         */
        function editRequestedEntity($object)
        {
            $this->gatekeeper();
            if (empty($object) || !$object->canRead()) {
                $this->forward(); // TODO: 404
                return false;
            }
            if (!$object->canEdit()) {
                $this->deniedContent();
            }

            return true;
        }

        /**
         * For a page that creates or edits an entity: an entity that is already stored must be one the requester may edit, before any of the
         * request is read into it. (A new one is the requester's own: `createGatekeeper()` has asked whether they may write.) A requester
         * who may not edit it gets the 403 page and the request ends.
         *
         * @param \Idno\Common\Entity $object The entity the request creates or edits; a new one has no `_id`
         */
        function editGatekeeper($object)
        {
            if (!empty($object->_id) && !$object->canEdit()) {
                $this->deniedContent();
            }
        }

        /**
         * Whether the requester may delete the entity a request names, and the answer when not, which ENDS the handler (a handler that goes on after a
         * refusal deletes what it refused: a script's POST, PUT or DELETE is not redirected). Only a logged-in requester who may edit it deletes it
         * (an account only by an administrator's session, which a signed API request never is, for an account is deleted by no one else, its owner
         * included); a post the requester may not read is answered as a missing one is. A caller that gets false returns at once: the page has
         * answered (a forward, which ends the request, or the 403 page, which does).
         *
         * An account is also refused (the requester is sent back with an explanation) when it is the requester's own or the last administrator's.
         *
         * @param  \Idno\Common\Entity|false|null $object what the lookup found
         * @return bool Whether the caller may delete the entity
         */
        function mayDeleteRequestedEntity($object): bool
        {
            $this->gatekeeper();
            if (empty($object) || !$object->canRead()) {
                $this->forward(); // TODO: 404

                return false;
            }
            if ($object instanceof \Idno\Entities\User) {
                $this->adminGatekeeper();
                // never one's own account, never the last administrator's: a site always keeps somebody who can administer it
                $why = $object->whyNotRemovableBy(\Idno\Core\Idno::site()->session()->currentUserId());
                if ($why !== '') {
                    $object->explainWhyNotRemovable($why);
                    $this->forward(\Idno\Http\RedirectTarget::sanitize((string) ($_SERVER['HTTP_REFERER'] ?? ''), \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL()));

                    return false;
                }
            } else if (!$object->canEdit()) {
                $this->deniedContent();
            }

            return true;
        }

        /**
         * What a DELETE to the address of an entity does: it is deleted only by a requester `mayDeleteRequestedEntity()` lets through.
         * A message says what was deleted, and the browser is sent back to where it came from.
         *
         * @param \Idno\Common\Entity|false|null $object what the lookup found
         */
        function deleteRequestedEntity($object)
        {
            if (!$this->mayDeleteRequestedEntity($object)) {
                return;
            }
            if ($object->delete()) {
                \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->esc_('%s was deleted.', [$object->getTitle()]));
            }
            $this->forward(\Idno\Http\RedirectTarget::sanitize((string) ($_SERVER['HTTP_REFERER'] ?? ''), \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL()));
        }

        /**
         * Says which entity this page is about, so shell templates and the page's metadata can read it.
         *
         * @param \Idno\Common\Entity $entity The entity this page is about
         */
        function setEntity($entity)
        {
            $this->entity = $entity;
        }

        /**
         * Returns the entity associated with this page, or null when none was set.
         *
         * @return \Idno\Common\Entity|null The entity set for this page, or null when none was set
         */
        function getEntity(): ?Entity
        {
            return $this->entity;
        }

        /**
         * Forgets the entity associated with this page.
         */
        function removeEntity()
        {
            $this->entity = null;
        }

        /**
         * Whether the address of this request ended in the `.md` of a permalink's Markdown form, which the router took off. Only the permalink a
         * controller serves takes the suffix (`Idno\Legacy\ControllerPage` answers for it); a page of a plugin's is never asked with it.
         *
         * @return bool True when the request's address ended in `.md`, false otherwise (always false here: only a permalink a controller serves says true)
         */
        function markdownSuffixRequested()
        {
            return false;
        }

        /**
         * Whether this request asks for the Markdown form of a post's permalink: the suffix `.md` on the permalink,
         * `?format=markdown`, `?_t=markdown` (or `md`), or an Accept header whose first choice is `text/markdown`
         * (\Idno\Markdown\MarkdownRequest). `?_t=markdown` asks any page for Markdown (Page::init() selects the type); the
         * suffix, `format` and the header are a permalink's alone, and the permalink page asks this.
         *
         * @return bool True when the request asks for the Markdown form, false when it does not
         */
        function wantsMarkdown()
        {
            return \Idno\Markdown\MarkdownRequest::wanted(
                $this->markdownSuffixRequested(),
                $this->getInput('format'),
                $this->getInput('_t'),
                $_SERVER['HTTP_ACCEPT'] ?? null
            );
        }

        /**
         * Says that what this address answers depends on the request's Accept header. A permalink page sends it with
         * every answer, whichever form it is.
         */
        function sendVaryAccept()
        {
            if (headers_sent()) {
                return;
            }
            // (once: a page that asks for the type and says so itself sends one line)
            foreach (headers_list() as $line) {
                if (preg_match('/^vary:(.*)$/i', $line, $m) === 1 && in_array('accept', array_map('trim', explode(',', strtolower($m[1]))), true)) {
                    return;
                }
            }
            header('Vary: Accept', false);
        }

        /**
         * For a permalink page, first thing: selects the `markdown` template type when the request asks for the Markdown
         * form (wantsMarkdown()), so that whatever the page answers from then on (the post, or the page that says it is
         * gone or may not be read) is a Markdown document.
         *
         * @return bool whether the type was selected
         */
        function selectMarkdownIfWanted()
        {
            return $this->wantsMarkdown() && \Idno\Core\Idno::site()->template()->setTemplateType('markdown');
        }

        /**
         * Answers with the Markdown form of an entity: YAML front matter, then its content as Markdown (the `markdown`
         * template type, whose headers DefaultTemplate::sendShellHeaders() sends). Call it only once the page has decided
         * that the viewer may read the entity. It does not return when the page is drawn.
         *
         * @param  Entity $object The entity to answer with
         * @return false|null False when the site has no `markdown` template type, otherwise nothing (the page is drawn)
         */
        function drawMarkdown(Entity $object)
        {
            $t = \Idno\Core\Idno::site()->template();
            if (!$t->setTemplateType('markdown')) {
                return false;
            }

            $t->__(['title' => $object->getTitle(), 'object' => $object, 'markdown_entity' => $object])->drawPage();
        }

        /**
         * Says whether this page is the permalink (the canonical address) of an object, and optionally which one.
         *
         * @param bool                      $status Is this a permalink? Defaults to 'true'
         * @param \Idno\Common\Entity|null $entity Optionally, the entity this page is associated with (kept only when `$status` is true)
         */
        function setPermalink(bool $status = true, Entity $entity = null)
        {
            $this->isPermalinkPage = $status;
            if ($status && $entity) {
                $this->setEntity($entity);
            }
        }

        /**
         * Is this page the permalink of some object? See isPermalinkFor() to ask about one entity.
         *
         * @return bool True when this page is the permalink of some object, false when it is not
         */
        function isPermalink()
        {
            return $this->isPermalinkPage;
        }

        /**
         * Is this page the permalink of this very entity?
         *
         * A page can be a permalink of something that is not the entity being drawn: the profile
         * is the permalink of a member, and draws that member's posts as a list. A template that
         * draws one entity (its comment block, the markup only its own page has) must ask this,
         * not isPermalink(). A permalink page with no entity associated counts as the permalink
         * of whatever is drawn on it.
         *
         * @param  Entity|null $entity The entity being drawn
         * @return bool True when this page is the permalink of that entity (or has no entity of its own), false otherwise
         */
        function isPermalinkFor($entity)
        {
            if (!$this->isPermalink()) {
                return false;
            }
            $own = $this->getEntity();
            if (empty($own)) {
                return true;
            }
            if (!($entity instanceof Entity)) {
                return false;
            }
            if ($own === $entity) {
                return true;
            }
            $id = $entity->getID();

            return !empty($id) && $id === $own->getID();
        }

        /**
         * Does nothing. Redirecting http to https is the web server's or the proxy's job.
         *
         * @deprecated Kept so that a plugin that still calls it keeps working.
         */
        function sslGatekeeper()
        {
        }

        /**
         * Has the page been requested over SSL (https)? A request that came through a proxy the site trusts counts as the proxy
         * said. A command-line process has no request, so the answer is whether the site's own address is https.
         *
         * @return bool True when the request came over https, false when it did not
         */
        static function isSSL()
        {
            // A command-line process (the queue's worker) has no request to say how it was made: the
            // site is https when its configured url is.
            if (defined('IDNO_CONSOLE') && !isset($_SERVER['REQUEST_METHOD'])) {
                $config = \Idno\Core\Idno::site()?->config();

                return $config !== null && str_starts_with((string) $config->url, 'https://');
            }

            return \Idno\Http\TrustedProxies::isSecure(\Idno\Http\TrustedProxies::requestFor($_SERVER));
        }

        /**
         * Returns the full address of the current request: the site's scheme and host with the request's path and query.
         *
         * @param  bool $tokenise If true, the address is returned as the array parse_url() makes, not as text.
         * @return string|array The address as text, or its parts when $tokenise is true
         */
        public function currentUrl($tokenise = false)
        {
            $url         = parse_url(\Idno\Core\Idno::site()->config()->url);
            $url['path'] = $_SERVER['REQUEST_URI'];

            if ($tokenise) {
                return $url;
            }

            return self::buildUrl($url);
        }

        /**
         * Does a path of the site match the address of this request? Useful for marking the current item of a menu, and it works
         * for a site installed in a subfolder. Leading and trailing slashes are ignored.
         *
         * @param  string $path Path, relative to the site's address
         * @return bool True when the path is the path of the current request, false when it is not
         */
        public function doesPathMatch($path)
        {

            $path = parse_url(\Idno\Core\Idno::site()->config()->url . trim($path, ' /') . '/');
            $current = $this->currentUrl(true);

            return trim($path['path'], ' /') == trim($current['path'], ' /');
        }

        /**
         * Builds an address from the parts parse_url() gives (a version of http_build_url() that needs no extension). The
         * parts `host` and `path` must be present.
         *
         * @param  array<string, mixed> $url The address's parts, as parse_url() gives them (`scheme`, `user`, `pass`, `host`, `port`, `path`, `query`, `fragment`)
         * @return string The address as text
         */
        public static function buildUrl(array $url)
        {
            if (!empty($url['scheme'])) {
                $page = $url['scheme'] . "://";
            } else {
                $page = '//';
            }

            // user/pass
            if ((isset($url['user'])) && !empty($url['user'])) {
                $page .= $url['user'];
            }
            if ((isset($url['pass'])) && !empty($url['pass'])) {
                $page .= ":" . $url['pass'];
            }
            if (!empty($url['user']) || !empty($url['pass'])) {
                $page .= "@";
            }

            $page .= $url['host'];

            if ((isset($url['port'])) && ($url['port'])) {
                $page .= ":" . $url['port'];
            }

            $page .= $url['path'];

            if ((isset($url['query'])) && ($url['query'])) {
                $page .= "?" . $url['query'];
            }

            if ((isset($url['fragment'])) && ($url['fragment'])) {
                $page .= "#" . $url['fragment'];
            }

            return $page;
        }

        /**
         * Sets an input value that can subsequently be retrieved by getInput.
         * Note that actual input variables (i.e., those supplied by GET or POST
         * variables) will still take precedence. An empty name is ignored.
         *
         * @param string $name  The input's name
         * @param mixed  $value The value getInput() gives for that name
         */
        function setInput($name, $value)
        {
            if (!empty($name)) {
                $this->data[$name] = $value;
            }
        }

        /**
         * The files uploaded under a field name of this request, one `\Idno\Http\Page\Upload` for each file (a field that is one file is
         * a list of one; a slot with no file is left out), then the files code attached with attachUpload(). Entities read the files of a
         * request here, never from $_FILES.
         *
         * @param string $name The form field's name
         * @return \Idno\Http\Page\Upload[] The uploaded files for that field, empty when there are none
         */
        function uploads(string $name): array
        {
            $files = new \Symfony\Component\HttpFoundation\FileBag(is_array($_FILES) ? $_FILES : []);

            return array_merge(\Idno\Http\Page\Upload::listFrom($files->all()[$name] ?? null), $this->attachedUploads[$name] ?? []);
        }

        /**
         * Adds a file the site itself obtained (one fetched from an address, a file known by another name) to the files of this request,
         * so uploads() returns it. A file named in a request is never made an upload this way: build it with `Upload::serverFile()`.
         *
         * @param string                 $name   The form field's name the file is added under
         * @param \Idno\Http\Page\Upload $upload The file to add
         */
        function attachUpload(string $name, \Idno\Http\Page\Upload $upload): void
        {
            $this->attachedUploads[$name][] = $upload;
        }

        /**
         * The Referer header of the request, as the browser sent it (empty when it sent none). See referrer() for the value kept when the page was set up.
         *
         * @return string|null The Referer header the browser sent, empty or null when it sent none
         */
        function getReferrer()
        {

            $referrer = $_SERVER['HTTP_REFERER'];

            if (empty($referrer)) {
                // TODO: Try other ways - e.g. for nginx
            }

            return $referrer;
        }

        /**
         * Detects whether the current web browser accepts the given content type.
         *
         * @param  string $contentType     The MIME content type.
         * @param  bool   $ignore_priority If true, the 'q' parameter is ignored and the method returns true if
         *                                 $contentType appears anywhere in the accept header (original
         *                                 behaviour), otherwise it'll return true only if it's the highest
         *                                 value parameter. See #1622
         * @return bool True when the type is accepted as $ignore_priority describes; false when it is not or the request has no Accept header
         */
        function isAcceptedContentType($contentType, $ignore_priority = false)
        {

            $headers = self::getallheaders();
            if (!empty($headers)) {

                if ($ignore_priority) {
                    if (!empty($headers['Accept'])) {
                        if (substr_count($headers['Accept'], $contentType)) {
                            return true;
                        }
                    }
                } else {
                    if (!empty($headers['Accept'])) {
                        $types = [];
                        $accepts = explode(',', $headers['Accept']);

                        foreach ($accepts as $accept) {
                            $q = 1; // default value

                            if (strpos($accept, ';q=')) {
                                list($accept, $q) = explode(';q=', $accept);
                            }

                            while (in_array($q, $types)) {
                                $q -= 000000000001;
                            } // fudge to give equal values order priority. TODO: do this a better way

                            $types[$accept] = $q;
                        }

                        arsort($types);

                        foreach ($types as $type => $value) {
                            return $type == $contentType;
                        }
                    }
                }
            }

            return false;
        }

        /**
         * The request's headers as a name-to-value array with the names in `Title-Case` (`Accept`, `If-Modified-Since`). It
         * works on servers (nginx, for one) that do not provide PHP's getallheaders().
         *
         * @return array<string, string> The header values, keyed by their `Title-Case` names
         */
        static function getallheaders()
        {
            $headers = array();
            foreach ($_SERVER as $name => $value) {
                if (substr($name, 0, 14) == 'REDIRECT_HTTP_') {
                    $name = substr($name, 9);
                }
                if (substr($name, 0, 5) == 'HTTP_') {
                    $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
                }
            }

            return $headers;
        }

        /**
         * Reads the bearer token a request presented in its `Authorization: Bearer <token>` header.
         *
         * @return string|null The token, or null when the request has none
         */
        public static function getBearerToken(): ?string
        {

            $headers = null;
            $serverheaders = \Idno\Common\Page::getallheaders();

            if (isset($serverheaders['Authorization'])) {
                $headers = trim($serverheaders["Authorization"]);
            } else if (isset($serverheaders['HTTP_AUTHORIZATION'])) {
                $headers = trim($serverheaders["HTTP_AUTHORIZATION"]);
            }

            if (!empty($headers)) {
                if (preg_match('/Bearer\s(\S+)/', $headers, $matches)) {
                    return trim($matches[1], '\'"');
                }
            }

            return null;
        }

        /**
         * Sets or adds a file asset that the page's template can ask for with getAssets(). Setting a name again replaces it.
         *
         * @param string $name  Name of the asset (e.g. 'idno', 'jquery')
         * @param string $value A URL or other value
         * @param string $class Class of asset (e.g. 'javascript', 'css')
         */
        public function setAsset(string $name, string $value, string $class)
        {
            if (!isset($this->assets) || !is_array($this->assets)) {
                $this->assets = array();
            }
            if (!isset($this->assets[$class]) || !is_array($this->assets)) {
                $this->assets[$class] = array();
            }

            $this->assets[$class][$name] = $value;
        }

        /**
         * Gets the assets of a class, by name.
         *
         * @param  string $class Class of asset (e.g. 'javascript', 'css')
         * @return array|false The values by name, or false when none were set for the class
         */
        public function getAssets(string $class)
        {
            if (isset($this->assets[$class])) {
                return $this->assets[$class];
            }

            return false;
        }

        /**
         * The address of the icon (favicon) for this page: the owner's picture when the site is set to use member pictures, the site's
         * backup image if that is set, otherwise the standard logo. Listeners to the `icon` event may replace it.
         *
         * @return string The address of the icon
         */
        public function getIcon()
        {
            $icon = \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k.png';

            if (\Idno\Core\Idno::site()->config()->user_avatar_favicons) {
                if ($user = \Idno\Core\Idno::site()->currentPage()->getOwner()) {
                    if ($user instanceof \Idno\Entities\User) {
                        $icon = $user->getIcon();
                    }
                }
            } else if (\Idno\Core\Idno::site()->config()->share_backup_url) {
                $icon = \Idno\Core\Idno::site()->config()->share_backup_url;
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent('icon', ['object' => $this], $icon);
        }

        /**
         * Retrieves the effective owner of this page (the member whose page it is), if one has been set
         *
         * @return bool|User False when no owner was set
         */
        function getOwner()
        {
            if (!empty($this->owner)) {
                if ($this->owner instanceof \Idno\Entities\User) {
                    return $this->owner;
                }
            }

            return false;
        }

        /**
         * Sets the given member as owner of this page. Anything that is not a User is ignored.
         *
         * @param \Idno\Entities\User $user The member whose page this is
         */
        function setOwner($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                $this->owner = $user;
            }
        }

        /**
         * Sends the headers that tell browsers and proxies not to keep this page.
         */
        public function setNoCache()
        {
            header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
            header("Cache-Control: post-check=0, pre-check=0", false);
            header("Pragma: no-cache");
        }

        /**
         * Sends the Last-Modified header for this page.
         * Takes a unix timestamp and outputs it as an RFC 2616 date.
         *
         * @param int $timestamp Unix timestamp.
         */
        public function setLastModifiedHeader(int $timestamp)
        {
            header('Last-Modified: ' . \Idno\Core\Time::timestampToRFC2616($timestamp));
        }

        /**
         * Answers 304 Not Modified, and ends the request, when the request has an If-Modified-Since header that is not later
         * than the given timestamp. A request with no such header goes on.
         *
         * @param int $timestamp Unix timestamp to compare the header against
         */
        public function lastModifiedGatekeeper($timestamp)
        {
            $headers = self::getallheaders();
            if (isset($headers['If-Modified-Since'])) {
                if (strtotime($headers['If-Modified-Since']) <= $timestamp) {
                    header('HTTP/1.1 304 Not Modified');
                    exit;
                }
            }
        }

        /**
         * Does the path (with its query and fragment) of this request match a pattern? The pattern is anchored at both ends and a
         * trailing slash is optional.
         *
         * @param  string $regex_string URL pattern in the same format as the page handler definition (without delimiters).
         * @return int|false 1 when it matches, 0 when it does not, false when the pattern is invalid
         */
        public function matchUrl($regex_string)
        {
            $url = $this->currentUrl(true);

            $page = $url['path'];

            if ((isset($url['query'])) && ($url['query'])) {
                $page .= "?" . $url['query'];
            }

            if ((isset($url['fragment'])) && ($url['fragment'])) {
                $page .= "#" . $url['fragment'];
            }

            $url = $page;

            // Now we've got our page url, match it against regex
            return preg_match('#^/?' . $regex_string . '/?$#', $url);
        }

    }

}
