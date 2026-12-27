<?php

    /**
     * Template management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Entities\User;

    /**
     * The site's template engine: draws a named template (Twig or `.tpl.php`, with plugin and theme replacements and extensions
     * applied), wraps a page in its shell, and sends the headers that go with the page's template type. Reach it with
     * `site()->template()`.
     *
     * Call `draw('entity/note')` for a part of a page and `drawPage()` (or `renderPage()` for a controller) for the whole page.
     * The template type (`default`, `json`, `rss`, `activitypub`, `markdown`, and so on) decides which version of a template is
     * used, and `autodetectTemplateType()` sets it from the request. A plugin changes what a template draws with
     * `extendTemplate()`, `prependTemplate()`, `replaceTemplate()` or `extendTemplateWithContent()`.
     *
     * Its helper methods (URLs, text parsing, formatting, template variables, sample text) live in the `Templating` traits it uses.
     */
    class DefaultTemplate extends \Idno\Core\Bonita\Templates
        implements Template
    {
        // Require sample texts
        use Templating\SampleText;

        // Utility URLs
        use Templating\Urls;

        // Parsing strings
        use Templating\Parsing;

        // Formatting functions
        use Templating\Formatting;

        // Template variables
        use Templating\Variables;

        // Data variables
        use Templating\Data;

        // Class manipulations stuff
        use Templating\Classes;


        // What plugins and themes extended, prepended and replaced, by template name. The properties
        // $extensions, $prepends, $replacements and $rendered_extensions read from it (see __get()).
        private ?\Idno\Templating\SlotRegistry $slots = null;

        // Keep track of data attributes to add to objects of certain types
        public $object_data = [];

        // Keep track of the HTML purifier
        public $purifier = false;

        // Override the shell for specific url roots
        public $url_shell_overrides = [];

        // Set by shellForPage(): the page being drawn is a settings page asked for as JSONP, which is drawn as HTML
        private bool $settingsShellAsJsonp = false;


        /**
         * Gives Bonita the site secret and creates the HTML purifier. The template type is detected later, with
         * `autodetectTemplateType()`.
         *
         * @param string|false $template A template type to start with; false for the default
         */
        function __construct($template = false)
        {
            \Idno\Core\Bonita\Main::siteSecret(\Idno\Core\Idno::site()->config()->site_secret);

            $this->purifier = new Purifier();

            return parent::__construct($template);
        }

        /**
         * A copy has registrations of its own: what is registered on it does not reach the original. The drawing helpers
         * rely on this to draw on a copy without leaving anything on the site's template.
         */
        function __clone()
        {
            $this->slots = $this->slots === null ? null : clone $this->slots;
        }

        /**
         * The registrations are read through the properties third-party code has always read
         * (extensions, prepends, replacements, rendered_extensions), as arrays. Any other name goes to the parent.
         *
         * @param  string $name The property's name
         * @return mixed The registrations as an array for the four names above; otherwise what the parent gives
         */
        function __get($name)
        {
            switch ($name) {
                case 'extensions':
                    return $this->slots()->extensionMap();
                case 'prepends':
                    return $this->slots()->prependMap();
                case 'replacements':
                    return $this->slots()->replacementMap();
                case 'rendered_extensions':
                    return $this->slots()->contentMap();
            }
            return parent::__get($name);
        }

        /**
         * The four registration properties are always set, as the arrays they were
         *
         * @param  string $name The property asked about
         * @return bool True for `extensions`, `prepends`, `replacements` and `rendered_extensions`, false for any other name
         */
        function __isset($name)
        {
            return in_array($name, ['extensions', 'prepends', 'replacements', 'rendered_extensions'], true);
        }

        /**
         * The registrations, made when first needed (a subclass need not call this class's constructor)
         *
         * @return \Idno\Templating\SlotRegistry The registry this template keeps its registrations in
         */
        private function slots()
        {
            return $this->slots ??= new \Idno\Templating\SlotRegistry();
        }

        /**
         * Makes this template keep its registrations in the given registry (the site's template uses the container's)
         *
         * @param \Idno\Templating\SlotRegistry $slots The registry that holds the extensions, prepends, replacements and added content
         */
        function useSlots(\Idno\Templating\SlotRegistry $slots)
        {
            $this->slots = $slots;
        }

        /**
         * The renderer that does the drawing, working with this template's registrations.
         *
         * @return \Idno\Templating\TemplateRenderer The parent's renderer, set to use this template's registrations
         */
        protected function renderer()
        {
            return parent::renderer()->withSlots($this->slots());
        }

        /**
         * Override a page shell based on the page root: a page whose address is the root, or under it, is drawn in this shell
         * (for web pages only: other template types keep their own shell). Slashes around the root are ignored.
         *
         * @param string $path_root Url base, e.g. 'settings'
         * @param string $shell     The shell, e.g. 'settings-shell'
         */
        public function addUrlShellOverride($path_root, $shell)
        {
            $this->url_shell_overrides[trim($path_root, ' /')] =  $shell;
        }

        /**
         * Draws a template by name, with the site's extensions, prepends and replacements applied. For the `shell` template the
         * strings in the `filter_shell` setting are then searched and replaced in the result.
         *
         * @param  string $templateName The name of the template to draw, such as `shell`
         * @param  bool   $returnBlank  Return a blank string when nothing was drawn (the template does not exist, or draws nothing)? Defaults to true; false returns false instead.
         * @param  bool   $replacements Honor template replacements? Defaults to true
         * @return false|string The drawn template; false when nothing was drawn and $returnBlank is false
         */
        function draw($templateName, $returnBlank = true, $replacements = true)
        {
            $result = (string)$this->renderer()->draw((string)$templateName, fn () => $this->vars, fn () => $this->getTemplateType(), $this, true, fn () => $this->fallbackToDefault, $replacements == true);

            if ($templateName == 'shell' && !empty(Idno::site()->config()->filter_shell)) {
                if (is_array(Idno::site()->config()->filter_shell)) {
                    foreach (Idno::site()->config()->filter_shell as $search => $replace) {
                        $result = str_replace($search, $replace, $result);
                    }
                }
            }

            if (!empty($result)) {
                return $result;
            }
            if ($returnBlank) {
                return '';
            }

            return false;
        }

        /**
         * Draws the page in its shell. With $echo (the default) this is the end of a legacy page's request: it takes the
         * session's messages, closes the session, sends the type's headers and Content-Length, prints the page and EXITS. A
         * controller does not call it: it calls `renderPage()`.
         *
         * @param  bool   $echo  Print the page and exit (true), or return it (false, which still closes the session and sends headers)
         * @param  string $shell Optional override of the page shell template to be used
         * @return false|string The drawn page when not echoing
         */
        function drawPage($echo = true, $shell = 'shell')
        {
            $shell = $this->shellForPage($shell);

            // Get messages and flush session
            $this->messages = \Idno\Core\Idno::site()->session()->getAndFlushMessages();

            // End session BEFORE we output any data
            \Idno\Core\Idno::site()->session()->finishEarly();

            $status = $this->pageStatus();
            $this->sendShellHeaders();

            if (!$echo) {
                return parent::drawPage(false, $shell);
            }

            $content = parent::drawPage(false, $shell);
            // The type's headers are those of the status the page ends with: a draw that set another status (an error the type has a form for) is
            // answered with that status's headers
            $ended = http_response_code();
            if (is_int($ended) && $ended !== $status && !headers_sent()) {
                $declared = $this->shellHeaders($ended);
                $before   = $this->shellHeaders($status);
                if ($declared !== $before) {
                    $names = array_map(static fn (array $header): string => strtolower($header[0]), $declared);
                    foreach ($before as [$name]) {
                        if (!in_array(strtolower($name), $names, true)) {
                            header_remove($name);
                        }
                    }
                    $this->sendHeaders($declared);
                }
            }
            header('Content-Length: ' . strlen($content));

            // Break long output to avoid an Apache performance bug
            foreach (str_split($content, 1024) as $chunk) {
                echo $chunk;
            }

            exit;
        }

        /**
         * What drawPage() draws and the headers it sends, returned: the page's shell as a string and the headers of this
         * template type for an answer of the status (ShellHeaders::for(), as [name, value] pairs), for a controller that makes
         * its own Response. As drawPage() does: the shell is chosen, the session's messages are taken and flushed, the session
         * is closed, and the headers are worked out before the shell is drawn; unlike it, nothing is echoed, sent or ended.
         *
         * @param  int           $status      The status the page is answered with
         * @param  string        $shell       Optional override of the page shell template to be used
         * @param  callable|null $sendHeaders Given the headers at the moment `drawPage()` sent them (after the session is closed, before the shell is
         *                                    drawn), for a caller that sends them to see what the draw does to them (`header_remove()`)
         * @param  bool          $exactShell  Draw a page of the `default` type in the shell named, whatever its address (a page under `/account/` that a visitor
         *                                    sees); every other type is chosen as for any page
         * @return array{body: string, headers: list<array{0: string, 1: string}>} The drawn page, and the headers it is answered with
         */
        function renderPage(int $status, $shell = 'shell', ?callable $sendHeaders = null, bool $exactShell = false)
        {
            $shell = $this->shellForPage($shell, $exactShell);

            $this->messages = \Idno\Core\Idno::site()->session()->getAndFlushMessages();

            \Idno\Core\Idno::site()->session()->finishEarly();

            $headers = $this->shellHeaders($status);
            if ($sendHeaders !== null) {
                $sendHeaders($headers);
            }

            try {
                return ['body' => (string) parent::drawPage(false, $shell), 'headers' => $headers];
            } finally {
                // (the flag describes this draw, which has its headers: a later header query on this object is not a settings page's)
                $this->settingsShellAsJsonp = false;
            }
        }

        /**
         * Draws the page in its shell as drawPage() does, but with none of its side effects: the session's messages are
         * neither shown nor used up (unless $useUpMessages), the session is left open and no header is sent. For a caller that
         * makes a Response of its own (a controller's 403 page).
         *
         * @param  bool   $echo           Print the page (true) or return it (false). It does not exit.
         * @param  string $shell          Optional override of the page shell template to be used
         * @param  bool   $useUpMessages  Show the session's messages and clear them, as drawPage() does
         * @return mixed the drawn page when not echoing
         */
        function drawPageWithoutSideEffects($echo = true, $shell = 'shell', $useUpMessages = false)
        {
            $shell = $this->shellForPage($shell);
            // (a caller that makes the page's whole answer, as drawPage() did, uses the session's messages up)
            $this->messages = $useUpMessages ? \Idno\Core\Idno::site()->session()->getAndFlushMessages() : [];

            try {
                return parent::drawPage($echo, $shell);
            } finally {
                // (the flag describes this draw: a later draw or header query on this object is not a settings page's)
                $this->settingsShellAsJsonp = false;
            }
        }

        /**
         * The shell a page is drawn in: the override is for web pages: JSON, a feed or any other type has the shell of its own
         * type. JSONP keeps the override, as it always had: its shell is a script that any site can load, and these pages hold
         * the account's and the site's settings, so they are never drawn as one.
         *
         * @param  string $shell      The shell asked for
         * @param  bool   $exactShell True to keep $shell as it is for a page of the `default` type, whatever its address
         * @return string The shell to draw the page in
         */
        private function shellForPage($shell, bool $exactShell = false)
        {
            $this->settingsShellAsJsonp = false;
            $type = strtolower((string) $this->getTemplateType());
            if ($exactShell && $type === 'default') {
                return $shell;
            }
            if (in_array($type, ['default', 'jsonp'], true)) {
                $current = null;
                $overridden = false;
                foreach ($this->url_shell_overrides as $url => $page_shell) {
                    $current ??= (string) \Idno\Core\Idno::site()->currentPage()->currentUrl();
                    $prefix = \Idno\Core\Idno::site()->config()->getDisplayURL() . $url;
                    // The root itself (`/admin`), and everything under it (`/admin/`, `/admin/email`, `/admin?x`); case matters
                    if (strpos($current, $prefix) === 0 && in_array((string) substr($current, strlen($prefix), 1), ['', '/', '?', '#'], true)) {
                        $shell = $page_shell;
                        $overridden = true;
                        // The HTML settings shell answers a request for a script: it is HTML (ShellHeaders says so), never a script.
                        $this->settingsShellAsJsonp = ($type === 'jsonp');
                    }
                }
                // A page that says it is a settings page (a controller's, or a kept shell with the flags of its action) on an address outside the roots above
                // is drawn in the settings shell as one under them: and a request for a script is answered as HTML
                $page = \Idno\Core\Idno::site()->currentPage();
                if (!$overridden && $page instanceof \Idno\Legacy\ControllerPage && \Idno\Core\Idno::site()->routes()->isSettingsPage($page)) {
                    $shell = 'settings-shell';
                    $this->settingsShellAsJsonp = ($type === 'jsonp');
                }
            }

            return $shell;
        }

        /**
         * Sends the headers of a page of this object's template type, as ShellHeaders declares them (`default`, `json`, `jsonp`,
         * `rss`, `kml`, `jsonfeed`, `activitypub`, `markdown`; another type has none): what each shell sent itself, before no
         * template sent a header. `shell/headers` is still drawn by the shells, as a place a plugin can extend (an extension may
         * call `header()`), and has no file of its own. Headers are sent with `header()`, so nothing is sent once output has started.
         */
        function sendShellHeaders()
        {
            $this->sendHeaders($this->shellHeaders($this->pageStatus()));
        }

        /**
         * The headers of a page of this template type, as [name, value] pairs in the order they are sent
         * (ShellHeaders::for()): for the Markdown type the canonical address too, which is the entity's, on its permalink,
         * else this page's without `_t`.
         *
         * @param  int $status The status the page is answered with
         * @return array The headers, each as [name, value]
         */
        function shellHeaders(int $status = 200)
        {
            $type      = strtolower((string) $this->getTemplateType());
            $canonical = null;
            if ($type === 'markdown' && $status === 200) {
                $entity    = $this->vars['markdown_entity'] ?? null;
                $canonical = $entity instanceof \Idno\Common\Entity ? $entity->getURL() : $this->markdownPageAddress();
            }

            return \Idno\Templating\ShellHeaders::for($type, $status, is_string($canonical) ? $canonical : null, $this->settingsShellAsJsonp);
        }

        /**
         * The status the page being drawn is answered with: the page's own for a page a controller serves (the process's status
         * is not set for it), else the one PHP has.
         *
         * @return int The HTTP status
         */
        private function pageStatus(): int
        {
            $page = \Idno\Core\Idno::site()->currentPage();
            if ($page instanceof \Idno\Legacy\ControllerPage) {
                return $page->response();
            }

            return http_response_code() ?: 200;
        }

        /**
         * @param array $headers [name, value] pairs
         */
        private function sendHeaders(array $headers)
        {
            foreach ($headers as [$name, $value]) {
                header($name . ': ' . $value, \Idno\Templating\ShellHeaders::replaces($name));
            }
        }

        /**
         * Whether the page being served is one of the site's or the account's settings pages: its address is under one of
         * the roots that have a shell of their own (`admin`, `account`: addUrlShellOverride()), or its class was registered
         * for a route under `/account/`. These pages hold stored secrets (keys, tokens, passwords) in their forms and, in
         * the older templates another type falls back to, in their text.
         *
         * @return bool True when the current page is a settings page
         */
        function isSettingsPage()
        {
            $page = \Idno\Core\Idno::site()->currentPage();
            if (empty($page)) {
                return false;
            }
            if (\Idno\Core\Idno::site()->routes()->isSettingsPage($page)) {
                return true;
            }
            $current = (string) $page->currentUrl();
            foreach (array_keys($this->url_shell_overrides) as $root) {
                $prefix = \Idno\Core\Idno::site()->config()->getDisplayURL() . $root;
                if (stripos($current, $prefix) === 0 && in_array((string) substr($current, strlen($prefix), 1), ['', '/', '?', '#', '.'], true)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * The address of a page that is not a permalink, for the Markdown form's canonical link and front matter: the page's own
         * address WITHOUT its query string and fragment (a reset code, an email address or a search in the address is not echoed).
         *
         * @return string The address up to its query string or fragment
         */
        function markdownPageAddress()
        {
            $address = (string) $this->getCurrentURLWithoutVar('_t');
            $cut     = strcspn($address, '?#');

            return substr($address, 0, $cut);
        }

        /**
         * Sends the headers of a Markdown document (the `markdown` type's shell sends none itself): the type, `nosniff`, the
         * cross-origin header every page has, and, for an answer that is not an error, the address of the page the
         * document is a form of as its canonical link: the entity's, on its permalink, else this page's without `_t`.
         */
        function sendMarkdownHeaders()
        {
            $status    = $this->pageStatus();
            $entity    = $this->vars['markdown_entity'] ?? null;
            $canonical = $status === 200 ? ($entity instanceof \Idno\Common\Entity ? $entity->getURL() : $this->markdownPageAddress()) : null;
            $this->sendHeaders(\Idno\Templating\ShellHeaders::for('markdown', $status, is_string($canonical) ? $canonical : null));
        }

        /**
         * Draws the syndication buttons (the services a post can be copied to) for a content type. The services, the content
         * type and the links are also left on the template's variables, so they show in the page's JSON.
         *
         * @param  string $content_type The content type the post is of, for example `note`
         * @param  array  $posse_links  containing Entity::getPosseLinks()
         * @return false|string The drawn buttons
         */
        function drawSyndication($content_type, $posse_links = [])
        {
            $variables = array('services'     => \Idno\Core\Idno::site()->syndication()->getServices($content_type),
                                   'content_type' => $content_type,
                'posseLinks'   => $posse_links);
            // Published on the page's template object on purpose: these three keys are part of the page's JSON output, not a side effect of drawing
            foreach ($variables as $name => $value) {
                $this->vars[$name] = $value;
            }
            // and the draw itself is on a copy, so nothing else of it stays on the site's template object. The template
            // replaces `services` with the details it draws (on the object it draws on): that is the value the JSON shows.
            $copy   = clone $this;
            $output = $copy->__($variables)->draw('content/syndication');
            if (array_key_exists('services', $copy->vars)) {
                $this->vars['services'] = $copy->vars['services'];
            }

            return $output;
        }

        /**
         * Draws generic pagination suitable for placing somewhere on a page (offset is drawn from the 'offset' input variable).
         * Returns an empty string when there is nothing to page: the offset is 0 and everything fits on one page. With no
         * $items_per_page the site's setting is used.
         *
         * @param  int   $count          Number of items in total (across all pages)
         * @param  int   $items_per_page Number of items you're displaying per page
         * @param  array $vars           Additional template variables
         * @return string The drawn pagination, empty when everything fits on one page
         */
        function drawPagination($count, $items_per_page = null, array $vars = [])
        {
            if (empty($vars)) {
                $vars = [];
            }
            if ($items_per_page == null) {
                $items_per_page = \Idno\Core\Idno::site()->config()->getItemsPerPage();
            }
            $page   = \Idno\Core\Idno::site()->currentPage();
            $offset = (int)$page->getInput('offset');
            if ($offset == 0 && $count <= $items_per_page) {
                return '';
            } else {
                $variables = array_merge(array('count' => $count, 'offset' => $offset, 'items_per_page' => $items_per_page), $vars);
                // Published on the page's template object on purpose: `items_per_page` is part of the page's JSON output, not a side effect of drawing
                $this->vars['items_per_page'] = $variables['items_per_page'];
                // and the draw itself is on a copy, so nothing else of it stays on the site's template object
                return (clone $this)->__($variables)->draw('shell/pagination');
            }

        }

        /**
         * Extend a template with another template. eg, template "plugin/atemplate"
         * could extend "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be automatically appended to
         * the end of the results of $template->draw('core/atemplate').
         *
         * @param string $templateName          The template that is extended
         * @param string $extensionTemplateName The template drawn after it
         * @param bool   $to_front              If set, this will add the template to the beginning of the template queue
         * @param string $templateType          The template type (such as 'default' or 'json') this applies to; '*' for all
         */
        function extendTemplate($templateName, $extensionTemplateName, $to_front = false, $templateType = '*')
        {
            $this->slots()->extend((string)$templateName, (string)$extensionTemplateName, (bool)$to_front, (string)$templateType);
        }

        /**
         * Prepend a template with another template. eg, template "plugin/atemplate"
         * could prepend "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be automatically placed in front of
         * the results of $template->draw('core/atemplate').
         *
         * @param string $templateName        The template that is prepended to
         * @param string $prependTemplateName The template drawn before it
         * @param bool   $to_front            If set, this will add the template to the beginning of the template queue
         */
        function prependTemplate($templateName, $prependTemplateName, $to_front = false)
        {
            $this->slots()->prepend((string)$templateName, (string)$prependTemplateName, (bool)$to_front);
        }

        /**
         * Replace a core template with another template. eg, template "plugin/atemplate"
         * could replace "core/atemplate"; if this is the case, the results of
         * $template->draw('plugin/atemplate') will be displayed instead of
         * $template->draw('core/atemplate'). Usually this isn't required - Idno replaces
         * templates automatically if you create one in your plugin with the same name -
         * but this function enables conditional replacements.
         *
         * @param string $templateName            The template that is replaced
         * @param string $replacementTemplateName The template drawn instead
         * @param string $templateType  The template type this applies to; '*' for all
         */
        function replaceTemplate($templateName, $replacementTemplateName, $templateType = '*')
        {
            $this->slots()->replace((string)$templateName, (string)$replacementTemplateName, (string)$templateType);
        }

        /**
         * Extends a given template with pre-rendered content. All pre-rendered content will be drawn after
         * template-driven content.
         *
         * @param string $templateName The template that is extended
         * @param string $content      The HTML to add after the template's own output
         */
        function extendTemplateWithContent($templateName, $content)
        {
            $this->slots()->extendWithContent((string)$templateName, (string)$content);
        }

        /**
         * Sets the site template's type from the request: the `_t` input if it names a type a request may ask for, else `json` for
         * a request that accepts JSON, or `activitypub` for one that accepts ActivityStreams. Otherwise the type is left alone.
         * Also marks the response as varying with the Accept header, so caches keep the answers apart.
         */
        function autodetectTemplateType()
        {
            if ($page = site()->currentPage()) {
                // What is drawn depends on the Accept header (a page, JSON, an ActivityPub object): a cache must keep the answers apart
                $page->sendVaryAccept();
                $template = $page->getInput('_t');
                if (!is_string($template)) {
                    $template = '';
                }
                $template = \Idno\Templating\TypeChain::requested($template);
                if (!empty($template)) {
                    // A request never selects a mail type (the mail sender does)
                    if (\Idno\Templating\TypeChain::requestable($template)) {
                        site()->template()->setTemplateType($template);
                    }
                } else if ($page->isAcceptedContentType('application/json')) {
                    site()->template()->setTemplateType('json');
                } else if ($page->isAcceptedContentType('application/ld+json; profile="https://www.w3.org/ns/activitystreams"') ||
                    $page->isAcceptedContentType('application/activity+json')) {
                    site()->template()->setTemplateType('activitypub');
                }
            }
        }

    }

}
