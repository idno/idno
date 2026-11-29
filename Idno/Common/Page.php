<?php

    /**
     * Handles pages in the system (and, by extension, the idno API).
     *
     * Developers should extend the getContent, postContent and dataContent
     * methods as follows:
     *
     * getContent: echoes HTML to the page
     *
     * postContent: handles content submitted to the page (assuming that form
     * elements were correctly signed)
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    use Idno\Entities\User;

    abstract class Page extends \Idno\Common\Component
    {

        // Property that defines whether this page may forward to
        // other pages. True by default.
        private $forward = true;

        // Where was this page forwarded from
        private $referrer = '';

        // Property intended to store parsed data from JSON magic input
        // variable
        private $data = [];

        // Stores the response code that we'll be sending back. Can be
        // changed with setResponse
        private $response = 200;

        // Stores arguments given to page handlers, for parsing of regular
        // expression matches
        public $arguments = [];

        // Is this the canonical permalink page for an object? Defaults
        // to no, but you can use $this->setPermalink() to change this
        private $isPermalinkPage = false;

        // If this page is associated with a particular entity, we'll
        // store it here so we can access it in shell templates etc
        private $entity = null;

        // Is this an XmlHTTPRequest (AJAX) call?
        public $xhr = false;

        // Who owns this page, anyway?
        private $owner = false;

        // Page assets that can be registered and set by plugins (javascript, css, etc)
        private $assets = array();

        function init()
        {
            if (!defined('IDNO_UNIT_TEST')) { // Don't do header stuff in unit tests
                header('X-Powered-By: https://idno.co');
                header('X-Clacks-Overhead: GNU Terry Pratchett');
                header('X-Idno-Build-Fingerprint: ' . \Idno\Core\TokenProvider::truncateToken(\Idno\Core\Version::fingerprint()));
            }
            if ($template = $this->getInput('_t')) {
                if (\Idno\Core\Idno::site()->template()->templateTypeExists($template)) {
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
         * Retrieves input.
         *
         * @param  string  $name    Name of the input variable
         * @param  mixed   $default A default return value if no value specified (default: null)
         * @param  boolean $filter  Whether or not to filter the variable for safety (default: null), you can pass
         *                          a callable method, function or enclosure with a definition like
         *                          function($name, $value), which will return the filtered result.
         * @return mixed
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
         * @return string
         */
        function getTextInput($name, $default = '')
        {
            return \Idno\Core\Input::text($this->getInput($name), $default);
        }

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
         * Set the response code for the page. Note: this will be overridden
         * if the main system response code is already not 200
         *
         * @param int $code
         */
        function setResponse(int $code)
        {
            $code           = (int)$code;
            $this->response = $code;
            http_response_code($this->response);
        }

        /**
         * Return the current response code for the page.
         *
         * @return int
         */
        function response():int
        {
            return $this->response;
        }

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
         * Finds a JSON payload associated with the current page request
         * and parses any variables into $this->data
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
         * Return the arguments sent to the page via regular expression
         *
         * @return array
         */
        function &arguments() : array
        {
            return $this->arguments;
        }

        /**
         * Provide access to page data
         *
         * @return array
         */
        function &data() : array
        {
            return $this->data;
        }

        /**
         * Is this an XHR page or not
         *
         * @return bool
         */
        function xhr(): bool
        {
            return $this->xhr;
        }

        /**
         * To be extended by developers
         */
        function getContent()
        {
            $this->setResponse(501);
        }

        /**
         * Automatically matches JSON/XMLHTTPRequest GET requests.
         * Sets the template to JSON and then calls get().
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
         * Internal function used to handle GET requests.
         * Performs some administration functions and hands off to
         * getContent().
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

        protected function debugLogToken()
        {

            $ts = "";
            if (empty($_REQUEST['__bTs'])) {
                \Idno\Core\Idno::site()->logging()->error("__bTs timestamp is missing");
            } else {
                $ts = \Idno\Core\Input::text($_REQUEST['__bTs']); // A text: a field sent as an array is logged as an empty one
            }

            $ta = "";
            if (empty($_REQUEST['__bTa'])) {
                \Idno\Core\Idno::site()->logging()->warning("__bTa action is missing");
            } else {
                $ta = \Idno\Core\Input::text($_REQUEST['__bTa']); // A text: a field sent as an array is logged as an empty one
            }

            $tk = "";
            if (empty($_REQUEST['__bTk'])) {
                \Idno\Core\Idno::site()->logging()->error("__bTk token is missing");
            } else {
                $tk = \Idno\Core\Input::text($_REQUEST['__bTk']); // A text: a field sent as an array is logged as an empty one
            }

            // No part of the token, the one expected, the site secret or the session id is logged:
            // each would help towards a form token that is valid.
            $debug = [
                'time' => $ts,
                'action' => $ta,
                'token_sent' => !empty($tk),
            ];
            \Idno\Core\Idno::site()->logging()->error("Token was not valid:\n\nDebug:" . json_encode($debug));
        }

        /**
         * Automatically matches JSON/XMLHTTPRequest POST requests.
         * Sets the template to JSON and then calls post().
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
         * Internal function used to handle POST requests.
         * Performs some administration functions, checks for the
         * presence of a POST token, and hands off to postContent().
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

            $return = null;
            if (\Idno\Core\Upload::requestWasTooLarge()) {

                // PHP threw the whole body away (post_max_size), form token included: say
                // that, rather than "Invalid token", and act on nothing
                $too_large = \Idno\Core\Upload::requestTooLargeMessage();
                \Idno\Core\Idno::site()->logging()->warning('A POST of ' . (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) . ' bytes to ' . \Idno\Core\QueryRedactor::uri($this->currentUrl()) . ' was larger than post_max_size and was discarded by PHP.');
                \Idno\Core\Idno::site()->session()->addErrorMessage($too_large);
                $this->setResponse(413);
                http_response_code(413);
                $return = false;
                if (!\Idno\Core\Idno::site()->session()->isAPIRequest() && !empty($_SERVER['HTTP_REFERER'])) {
                    // Back to the form it came from: its path on this site only, whatever
                    // host the referrer names (the site may be reached under several)
                    $back = '/' . ltrim((string) parse_url((string) $_SERVER['HTTP_REFERER'], PHP_URL_PATH), '/');
                    if ($query = (string) parse_url((string) $_SERVER['HTTP_REFERER'], PHP_URL_QUERY)) {
                        $back .= '?' . $query;
                    }
                    $this->forward(\Idno\Pages\Session\Login::sanitizeRedirectUrl($back));
                }

            } else if (\Idno\Core\Idno::site()->session()->isAPIRequest() || \Idno\Core\Idno::site()->actions()->validateToken($this->currentUrl(), false) || \Idno\Core\Idno::site()->actions()->validateToken('', false)) {
                $this->parseJSONPayload();
                $return = $this->postContent();
            } else {

                $this->debugLogToken();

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
                $this->forward(); // If we haven't forwarded yet, do so (if we can)
            }

            //if (http_response_code() != 200) {
            http_response_code($this->response);
            //}
        }

        /**
         * To be extended by developers
         */
        function postContent()
        {
            $this->setResponse(501);
        }

        /**
         * Default handling of OPTIONS (mostly to handle CORS)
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
         * Return the referrer, or an empty string
         *
         * @return string
         */
        function referrer() : string
        {
            return $this->referrer;
        }

        /**
         * Move the browser on after a post was deleted. Back to the page the request came from,
         * unless that page was the post itself (its permalink, its edit page or its delete page),
         * which no longer exists. Then: the list of the member's drafts, if the post was a draft
         * and the site has such a page (a theme says so by answering the "drafts/url" event), and
         * otherwise the home page.
         *
         * @param \Idno\Common\Entity $object The post that was deleted
         */
        function forwardAfterDelete(\Idno\Common\Entity $object)
        {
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
                    // Only to a page of this site
                    $this->forward(\Idno\Pages\Session\Login::sanitizeRedirectUrl($referrer));
                }
            }

            if ($object->getPublishStatus() === 'draft') {
                $drafts = \Idno\Core\Idno::site()->events()->triggerEvent('drafts/url', ['object' => $object], '');
                if (is_string($drafts) && $drafts !== '') {
                    $this->forward($drafts);
                }
            }

            $this->forward();
        }

        /**
         * If this page is allowed to forward, send a header to move
         * the browser on. Otherwise, do nothing
         *
         * @param string $location Location to forward to (eg "/foo/bar")
         * @param bool   $exit     If set to true (which it is by default), execution finishes once the header is sent.
         */
        function forward(string $location = '', bool $exit = true)
        {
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
                 * redirection to other sites (eg an Idno hub).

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
            } else if ($exit && $this->xhr) {
                // A script's request (XMLHttpRequest) is not redirected, but the caller
                // meant the request to end here: going on would run whatever follows a
                // refusal that was written as a redirect. (A page whose forwarding was
                // turned off for another reason, a webmention's, is left to go on.)
                $this->endWithoutForwarding();
            }
        }

        /**
         * End a request that would have been redirected, for a page that does not forward (a
         * script's POST, PUT or DELETE): the answer a handler that returned at this point
         * has always had. No Location, the status that was set, and no body, or, for an API
         * request, the page with the session's messages.
         */
        private function endWithoutForwarding()
        {
            $session = \Idno\Core\Idno::site()->session();
            if ($session->isAPIRequest()) {
                if (http_response_code() == 200) {
                    $this->setResponse(400);
                }
                $messages = $session->getMessages();
                if (empty($messages)) {
                    $session->addErrorMessage(\Idno\Core\Idno::site()->language()->_("Something went wrong."));
                }
                echo \Idno\Core\Idno::site()->template()->drawPage();
            }
            http_response_code($this->response);
            $session->finishEarly();
            exit;
        }

        /**
         * Forwards to login page with optional forward param
         *
         * @param string $fwd
         * @param bool   $string If set to true, will return a string instead of forwarding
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
         * Automatically matches JSON/XMLHTTPRequest PUT requests.
         * Sets the template to JSON and then calls put().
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
         * What a PUT or a DELETE with no valid form token does: the site's 403 page, in the request's template type.
         * It is a refusal, not a failure of the page: anybody can send one, so it is neither logged as critical nor
         * mailed to the administrator, and the handler never runs. deniedContent() ends the request.
         */
        protected function refuseWithoutToken()
        {
            $this->debugLogToken();
            $this->deniedContent(\Idno\Core\Idno::site()->language()->_('The page you were on timed out.'));
        }

        /**
         * Internal function used to handle PUT requests.
         * Performs some administration functions, checks for the
         * presence of a form token, and hands off to postContent().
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
                $this->forward(); // If we haven't forwarded yet, do so (if we can)
            }

            if (http_response_code() != 200) {
                http_response_code($this->response);
            }
        }

        /**
         * To be extended by developers
         */
        function putContent()
        {
            $this->setResponse(501);
        }

        /**
         * Automatically matches JSON/XMLHTTPRequest PUT requests.
         * Sets the template to JSON and then calls delete().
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
         * Internal function used to handle DELETE requests.
         * Performs some administration functions, checks for the
         * presence of a form token, and hands off to postContent().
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
                $this->forward(); // If we haven't forwarded yet, do so (if we can)
            }

            if (http_response_code() != 200) {
                http_response_code($this->response);
            }
        }

        /**
         * To be extended by developers
         */
        function deleteContent()
        {
            $this->setResponse(501);
        }

        /**
         *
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
         * To be extended by developers.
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
         * Whether this page, as routed for the address it was found for (see $arguments), is
         * one a webmention can be received for. The webmention endpoint asks before it fetches
         * the source, so a mention of an address that names nothing costs no request. By
         * default a page takes mentions when it overrides webmentionContent(); a page that
         * stands for something that may not exist (a post, a member) also checks that it does.
         * To be extended by developers.
         *
         * @return bool
         */
        function takesWebmentions(): bool
        {
            return (new \ReflectionMethod($this, 'webmentionContent'))->getDeclaringClass()->getName() !== self::class;
        }

        /**
         * Page handler for when a resource has disappeared.
         */
        function goneContent()
        {
            $this->setResponse(410);
            http_response_code($this->response);

            header_remove('X-Idno-CSRF-Ts');
            header_remove('X-Idno-CSRF-Token');

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/410'), 'title' => \Idno\Core\Idno::site()->language()->_('This content isn\'t here.')))->drawPage();
            exit;
        }

        /**
         * Page handler for when a resource doesn't exist.
         */
        function noContent()
        {
            $this->setResponse(404);
            http_response_code($this->response);

            header_remove('X-Idno-CSRF-Ts');
            header_remove('X-Idno-CSRF-Token');

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/404'), 'title' => \Idno\Core\Idno::site()->language()->_('This page can\'t be found.')))->drawPage();
            exit;
        }

        /**
         * Flushes content to the browser and continues page working asynchronously.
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
         * to create content. Returns a 403 and forwards to the home page if
         * the user can't create content.
         */
        function createGatekeeper()
        {
            if (!\Idno\Core\Idno::site()->canWrite()) {
                $this->deniedContent();
            }
            $this->gatekeeper();
        }

        /**
         * For a page that changes an entity found from the request (its own address): nothing
         * with a side effect (a file stored, an address fetched, a post announced) happens
         * before this has been passed. A visitor is refused; something the requester may not
         * read is answered as something missing is (false: the caller ends there, because
         * forward() does not end a script's request); a requester who may not edit is refused.
         *
         * @param  \Idno\Common\Entity|false|null $object What the lookup found
         * @return bool Whether the caller may go on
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
         * For a page that creates or edits an entity: one that is already stored must be one
         * the requester may edit, before any of the request is read into it. (A new one is the
         * requester's own: createGatekeeper() has asked whether they may write.)
         *
         * @param \Idno\Common\Entity $object
         */
        function editGatekeeper($object)
        {
            if (!empty($object->_id) && !$object->canEdit()) {
                $this->deniedContent();
            }
        }

        /**
         * For a page that deletes an entity: the requester must be allowed to edit it, and the
         * answer to anybody else is the 403 page, which ends the request (a refusal written as
         * a redirect does not end a script's request). An account is not a post: it is deleted
         * only by an administrator's browser session (which a signed API request never is),
         * and never one's own or that of the last administrator who can sign in
         * (User::canBeDemotedOrDeletedBy(), the rule of the administrators' Users page).
         *
         * @param \Idno\Common\Entity $object
         */
        function deleteGatekeeper($object)
        {
            $this->gatekeeper();
            if ($object instanceof \Idno\Entities\User) {
                $this->adminGatekeeper();
                // The rule of the Users page: not one's own, not the last administrator's
                if (!$object->canBeDemotedOrDeletedBy(\Idno\Core\Idno::site()->session()->currentUserUUID())) {
                    $this->deniedContent();
                }
            } else if (!$object->canEdit()) {
                $this->deniedContent();
            }
        }

        /**
         * For the delete page of a post: the post the request names, once it is known that the
         * requester may delete it. Something that is not there and something the requester may
         * not read are answered the same way (back to the home page, and the request ends: the
         * caller never sees an empty value), and anybody else who may not delete it gets the 403
         * page. A page that deletes or asks "delete this?" goes through here before it uses the
         * post.
         *
         * @param \Idno\Common\Entity|false|null $object What the lookup found
         * @return \Idno\Common\Entity
         */
        function deletableEntity($object)
        {
            $this->gatekeeper();
            if (empty($object) || !$object->canRead()) {
                $this->forward(); // TODO: 404

                exit; // forward() ends the request; this is for a page that does not forward
            }
            $this->deleteGatekeeper($object);

            return $object;
        }

        /**
         * What a DELETE to the address of an entity does. Only a logged-in requester who may
         * edit it deletes it, and something they may not read is answered as something missing
         * is, for a script's request too. An account is deleted only by an administrator's
         * session (which a signed API request never is), and never one's own: a site keeps an
         * administrator, and a credential for publishing does not reach account changes.
         * Entity::delete() does not ask any of this.
         *
         * @param \Idno\Common\Entity|false|null $object What the lookup found
         */
        function deleteRequestedEntity($object)
        {
            $this->gatekeeper();
            if (empty($object) || !$object->canRead()) {
                $this->forward(); // TODO: 404

                return;
            }
            $this->deleteGatekeeper($object);
            if ($object->delete()) {
                \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->esc_('%s was deleted.', [$object->getTitle()]));
            }
            $this->forwardBack();
        }

        /**
         * Send the browser back to the page the request says it came from, if that is a page
         * of this site, and to the home page otherwise.
         */
        function forwardBack()
        {
            $this->forward(\Idno\Pages\Session\Login::sanitizeRedirectUrl($_SERVER['HTTP_REFERER'] ?? ''));
        }

        /**
         * Where a form asks to go once it is saved (its "forward-to" field), if that is an
         * address of this site.
         *
         * @param  string $default Where to go when the form names nowhere
         * @return string
         */
        function forwardToTarget($default = '')
        {
            $asked = $this->getInput('forward-to');
            if (!is_string($asked) || trim($asked) === '') {
                return $default;
            }

            return \Idno\Pages\Session\Login::sanitizeRedirectUrl($asked);
        }

        /**
         * You can't see this.
         */
        function deniedContent($title = '')
        {
            $this->setResponse(403);
            http_response_code($this->response);

            header_remove('X-Idno-CSRF-Ts');
            header_remove('X-Idno-CSRF-Token');

            $t = \Idno\Core\Idno::site()->template();
            $t->__(array('body' => $t->draw('pages/403'), 'title' => $title))->drawPage();
            exit;
        }

        /**
         * Ensure this can only be called via xhr.
         */
        function xhrGatekeeper()
        {
            if (!$this->xhr) {
                $this->deniedContent();
            }
        }

        /**
         * Ensure that a page is passed valid tokens.
         * This is useful for api endpoints.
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
         * get at them. Sets response code 401 and tries to forward
         * to the front page.
         */
        function gatekeeper()
        {
            if (!\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                $this->deniedContent();
            }
        }

        /**
         * Placed in pages to ensure that only logged-out users can
         * get at them. Sets response code 401 and tries to forward
         * to the front page.
         */
        function reverseGatekeeper()
        {
            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                $this->deniedContent();
            }
        }

        /**
         * Placed in pages to ensure that only logged-in site administrators can
         * get at them. Sets response code 401 and tries to forward
         * to the front page.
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
         * Sets the entity on the page to the specified object
         *
         * @param object $entity
         */
        function setEntity($entity)
        {
            $this->entity = $entity;
        }

        /**
         * Returns the entity associated with this page, if it exists
         *
         * @return \Idno\Common\Entity|null
         */
        function getEntity(): ?Entity
        {
            return $this->entity;
        }

        /**
         * Removes any entity associated with this page
         */
        function removeEntity()
        {
            $this->entity = null;
        }

        /**
         * Is this page a permalink for an object? This should be set to 'true'
         * if it is. Optionally, we can also associate the page with the object here.
         *
         * @param bool   $status Is this a permalink? Defaults to 'true'
         * @param object $entity Optionally, an entity this page is associated with
         */
        function setPermalink(bool $status = true, Entity $entity = null)
        {
            $this->isPermalinkPage = $status;
            if ($status && $entity) {
                $this->setEntity($entity);
            }
        }

        /**
         * Is this page a permalink for an object?
         *
         * @return bool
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
         * not isPermalink(). A permalink page with no entity associated (an annotation's page,
         * for example) counts as the permalink of whatever is drawn on it.
         *
         * @param  Entity|null $entity The entity being drawn
         * @return bool
         */
        function isPermalinkFor($entity)
        {
            if (!$this->isPermalinkPage) {
                return false;
            }
            if (empty($this->entity)) {
                return true;
            }
            if (!($entity instanceof Entity)) {
                return false;
            }
            if ($this->entity === $entity) {
                return true;
            }
            $uuid = $entity->getUUID();

            return !empty($uuid) && $uuid === $this->entity->getUUID();
        }

        /**
         * Force connection over SSL.
         * If a page is requested over HTTP, this function will issue a 307 redirect to force
         * the connection over TLS. 307 is used to preserve POST data on a web services call.
         */
        function sslGatekeeper()
        {
            if (!static::isSSL() && empty(\Idno\Core\Idno::site()->config()->ignore_ssl_gatekeeper) && \Idno\Core\Idno::site()->config()->hasSSL()) {

                $url = str_replace('http://', 'https://', $this->currentUrl());

                header("HTTP/1.1 307 Temporary Redirect");
                header("Location: $url");

                exit;
            }
        }

        /**
         * Has the page been requested over SSL?
         *
         * @return boolean
         */
        static function isSSL()
        {
            if (isset($_SERVER['HTTPS'])) {
                if ($_SERVER['HTTPS'] == '1') {
                    return true;
                }
                if (strtolower($_SERVER['HTTPS']) == 'on') {
                    return true;
                }
            } else if (isset($_SERVER['SERVER_PORT']) && ($_SERVER['SERVER_PORT'] == '443')) {
                return true;
            }

            if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) == 'https') {
                return true;
            }

            return false;
        }

        /**
         * Return the full URL of the current page.
         *
         * @param  $tokenise bool If true then an exploded tokenised version is returned.
         * @return url|array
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
         * Helper function to see if the given Idno base path matches the current page URL.
         * This is useful for setting active on menus in subdirectory installs.
         *
         * @param  type $path Path, relative to the Idno base
         * @return bool
         */
        public function doesPathMatch($path)
        {

            $path = parse_url(\Idno\Core\Idno::site()->config()->url . trim($path, ' /') . '/');
            $current = $this->currentUrl(true);

            return trim($path['path'], ' /') == trim($current['path'], ' /');
        }

        /**
         * Construct a URL from array components (basically an implementation of http_build_url() without PECL.
         *
         * @param  array $url
         * @return string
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
         * variables) will still take precedence.
         *
         * @param string $name
         * @param mixed  $value
         */
        function setInput($name, $value)
        {
            if (!empty($name)) {
                $this->data[$name] = $value;
            }
        }

        /**
         * Get the referrer information for the current page.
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
         * @return bool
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
         * Shim for running on nginx, which doesn't provide the
         * getallheaders function
         *
         * @return array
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
         * Retrieve bearer token passed to this page, if any.
         *
         * @return string|null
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
         * Set or add a file asset.
         *
         * @param type $name  Name of the asset (e.g. 'idno', 'jquery')
         * @param type $class Class of asset (e.g. 'javascript', 'css')
         * @param type $value A URL or other value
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
         * Get assets of a given class.
         *
         * @param  type $class
         * @return array
         */
        public function getAssets(string $class)
        {
            if (isset($this->assets[$class])) {
                return $this->assets[$class];
            }

            return false;
        }

        /**
         * Get an icon for this page.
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
         * Retrieves the effective owner of this page, if one has been set
         *
         * @return bool|User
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
         * Sets the given user as owner of this page
         *
         * @param $user
         */
        function setOwner($user)
        {
            if ($user instanceof \Idno\Entities\User) {
                $this->owner = $user;
            }
        }

        /**
         * Set headers to ensure that the current page is not cached.
         */
        public function setNoCache()
        {
            header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
            header("Cache-Control: post-check=0, pre-check=0", false);
            header("Pragma: no-cache");
        }

        /**
         * Set the last updated header for this page.
         * Takes a unix timestamp and outputs it as RFC2616 date.
         *
         * @param int $timestamp Unix timestamp.
         */
        public function setLastModifiedHeader(int $timestamp)
        {
            header('Last-Modified: ' . \Idno\Core\Time::timestampToRFC2616($timestamp));
        }

        /**
         * Simplify if modified since checks.
         * Set a 304 not modified if the client's copy (If-Modified-Since) is not older than the given timestamp.
         * Call this only after the page's own access checks.
         *
         * @param type $timestamp Timestamp to check
         */
        public function lastModifiedGatekeeper($timestamp)
        {
            if (\Idno\Core\ConditionalRequest::notModified($_SERVER['REQUEST_METHOD'] ?? 'GET', self::getallheaders(), $timestamp)) {
                header('HTTP/1.1 304 Not Modified');
                exit;
            }
        }

        /**
         * Return whether the current page URL matches the given regex string.
         *
         * @param type $regex_string URL string in the same format as the page handler definition.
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
