<?php

    /**
     * Base Idno class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Common\Page;
    use Idno\Entities\User;

    /**
     * The site: the one object that holds the running Idno site's services and answers questions about it.
     *
     * Legacy code and plugins reach it through the static `site()` accessor, then ask it for a service:
     * `config()`, `session()`, `db()`, `events()`, `routes()`, `plugins()`, `themes()`, `template()`, `language()`,
     * `queue()`, `logging()`, `cache()`, `syndication()` and `actions()`. The services themselves are built by the
     * kernel's container (see `container()`) and handed over while the site starts.
     *
     * Building it loads the settings, the language, the session and the plugins, registers the core routes, signs
     * in the member the request names, and runs any pending upgrade steps. It cannot be serialised. New code takes
     * the services it needs through its constructor instead of calling this class.
     */
    class Idno extends \Idno\Common\Component
    {
        // Install Idno deprecated functions
        use Deprecated\Idno;

        private $db;
        private $filesystem;
        private $config;
        private $session;
        private $template;
        private $language;
        private $actions;
        private $plugins;
        private $dispatcher;
        private $queue;
        private $routes;
        private $syndication;
        /* @var \Psr\Log\LoggerInterface $logging */
        private $logging;
        /* @var \Idno\Core\Idno $site */
        private static $site;
        /* @var \Psr\Container\ContainerInterface $container */
        private static $container;
        private $currentPage;
        private $cache;
        private $statistics;
        private $site_details;

        /**
         * Builds the site: runs the component start-up (init(), then registerPages()), then signs in the member the
         * request names, announces a retired theme to an administrator, and applies any upgrade steps that are due.
         *
         * Signing in comes last so plugins and pages are registered and can answer the events it triggers.
         *
         * @throws \Idno\Legacy\NotInstalledException When there is no configuration yet (see init()).
         */
        function __construct()
        {
            parent::__construct();
            // auth the user after all the plugins and pages have registered so they can respond to events
            $this->session()->tryAuthUser();
            $this->themes()->announceRetiredTheme();
            $this->upgrade();
        }

        /**
         * Makes this object the current site and fetches the services from the container: routes, events, settings,
         * database, file store, logger, session, actions, template, language, syndication, queue, statistics and cache.
         *
         * Reads the boot configuration files and then the stored settings. A failure to read the stored settings is
         * reported and the site carries on with the boot configuration. Registers the core translations and the
         * user events.
         *
         * @throws \Idno\Legacy\NotInstalledException When no configuration exists, so the entry point can send the
         *         visitor to the installer.
         * @throws \Idno\Exceptions\TechnicalConfigurationException When the site's base URL cannot be worked out.
         */
        function init()
        {
            self::$site       = $this;
            $this->routes     = self::container()->get(PageHandler::class);
            $this->dispatcher = self::container()->get(EventDispatcher::class);
            $this->config     = self::container()->get(Config::class);
            if ($this->config->isDefaultConfig()) {
                // Idno\Legacy\LegacyBootstrap checks this before constructing anything; the
                // entry points send the redirect to the installer.
                throw new \Idno\Legacy\NotInstalledException('Idno is not installed: no config.ini or config.json was found.');
            }

            // We need to load initial values from the .ini files
            $this->config()->loadIniFiles();

            // Services are built by Idno\Legacy\LegacyServiceFactory when first fetched.
            $this->db         = self::container()->get(DataConcierge::class);
            $this->filesystem = self::container()->get(\Idno\Files\FileSystem::class);

            $this->logging = self::container()->get(Logging::class);
            try {
                $this->config->load();
            } catch (\Throwable $e) {
                error_log('Idno: Failed to load config from database: ' . $e->getMessage());
            }

            if (isset($this->config->loglevel) && $this->logging instanceof Logging) {
                $this->logging->setLogLevel($this->config->loglevel);
            }

            $this->session      = self::container()->get(Session::class);
            $this->actions      = self::container()->get(Actions::class);
            $this->site_details = $this->site_details();
            $this->template     = self::container()->get(Template::class);
            $this->language     = self::container()->get(Language::class);
            $this->language()->register(new GetTextTranslation()); // Register the core translations (domain idno)
            $this->syndication  = self::container()->get(Syndication::class);
            $this->queue        = self::container()->get(EventQueue::class);
            $this->statistics   = self::container()->get(\Idno\Stats\StatisticsCollector::class);

            // Log some page statistics
            \Idno\Stats\Timer::start('script');
            register_shutdown_function(
                function () {
                    $stats = \Idno\Core\Idno::site()->statistics();
                    if (!empty($stats)) {
                        $stats->timing('timer.script', \Idno\Stats\Timer::value('script'));
                    }
                }
            );

            // The cache is the old cache API over the site's one cache pool
            $this->cache = self::container()->get(\Idno\Caching\PersistentCache::class);

            // No URL is a critical error, default base fallback is now a warning (Refs #526)
            if (!defined('IDNO_CONSOLE')) {
                if (!$this->config->url) {
                    throw new \Idno\Exceptions\TechnicalConfigurationException('Idno was unable to work out your base URL! You might try setting url="http://yourdomain.com/" in your config.ini');
                }
                if ($this->config->url == '/') {
                    $this->logging->warning(
                        'Base URL has defaulted to "/" because Idno was unable to detect your server name. '
                        . 'This may be because you\'re loading Idno via a script. '
                        . 'Try setting url="http://yourdomain.com/" in your config.ini to remove this message'
                    );
                }
            }

            User::registerEvents();
        }

        /**
         * Registers the core routes (home page, posts and their annotations, profiles, files, search, tags, robots.txt,
         * drafts and a few small services), then loads the plugins and the theme.
         *
         * Plugins and the theme load last so a plugin that registers a route for one of these addresses is
         * handled after the core's registration.
         */
        function registerPages()
        {
            $permalink_route = \Idno\Common\Entity::getPermalinkRoute();

            /**
             * Homepage
            */
            $this->routes()->addRoute('/?', '\Idno\Pages\Homepage');
            // (the feeds, search, tags, small files and the token endpoint are served by controllers: core's registrations stay where they were, held by a
            // placeholder, so that the legacy router's rules still decide what a plugin's registration does to them: see \Idno\Legacy\ControllerRoute)
            $this->routes()->addRoute('/feed\.xml', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/feed/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/rss\.xml', \Idno\Legacy\ControllerRoute::class);
            // (a content type's name in another language may hold accented letters: the bytes of UTF-8, \x80-\xFF, are part of a name)
            $this->routes()->addRoute('/content/([A-Za-z\x80-\xFF\-\/]+)', '\Idno\Pages\Homepage');

            /**
             * Individual entities / posting / deletion
            */
            $this->routes()->addRoute('/view/:id/?', '\Idno\Pages\Entity\View');
            $this->routes()->addRoute('/s/:id/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute($permalink_route . '/?', '\Idno\Pages\Entity\View');
            // (the edit, delete and attachment pages are served by controllers: core's registrations stay where they were, held by the placeholder)
            $this->routes()->addRoute('/edit/:id/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/delete/:id/?', \Idno\Legacy\ControllerRoute::class);

            $this->routes()->addRoute('/attachment/:id/:id/?', \Idno\Legacy\ControllerRoute::class);

            /**
             * Annotations
            */
            // (the pages of a post's annotations are served by controllers: core's registrations stay where they were, held by placeholders that name the
            // controller actions, so that the legacy router's rules still decide what a plugin's registration does to them)
            $this->routes()->addRoute('/view/:id/annotations/:id?', \Idno\Legacy\Placeholder\AnnotationView::class);
            $this->routes()->addRoute($permalink_route . '/annotations/:id?', \Idno\Legacy\Placeholder\AnnotationView::class);
            $this->routes()->addRoute($permalink_route . '/annotations/:id/delete/?', \Idno\Legacy\Placeholder\AnnotationDelete::class); // Delete annotation
            $this->routes()->addRoute($permalink_route .'/annotation/delete/?', \Idno\Legacy\Placeholder\AnnotationDelete::class); // Delete annotation alternate
            $this->routes()->addRoute('/annotation/post/?', \Idno\Legacy\ControllerRoute::class);
            // the other layouts a site could choose for a post's address, before it had one: a post's address, and the address of one of its annotations, are
            // sent to the address they have now. After the annotation routes, so that an address of the one layout is never taken for another's (the list of
            // the annotations of a post whose slug is two digits, `/2026/12/annotations/`, is the annotation route's)
            $this->routes()->addRoute('/[0-9]{4}/[0-9]{2}/([^/.]+)/?', \Idno\Legacy\Placeholder\PermalinkOtherLayout::class);
            $this->routes()->addRoute('/[0-9]{4}/[0-9]{2}/[0-9]{2}/([^/.]+)/?', \Idno\Legacy\Placeholder\PermalinkOtherLayout::class);
            $this->routes()->addRoute('/[0-9]{4}/[0-9]{2}/([^/.]+)/annotations/:id?', \Idno\Legacy\Placeholder\AnnotationOtherLayout::class);
            $this->routes()->addRoute('/[0-9]{4}/[0-9]{2}/[0-9]{2}/([^/.]+)/annotations/:id?', \Idno\Legacy\Placeholder\AnnotationOtherLayout::class);

            /**
             * Bookmarklets and sharing
            */
            $this->routes()->addRoute('/share/?', \Idno\Legacy\ControllerRoute::class);

            /**
             * Mobile integrations
            */
            $this->routes()->addRoute('/chrome/manifest\.json', \Idno\Legacy\ControllerRoute::class);

            /**
             * Service worker
            */
            $this->routes()->addRoute('/service-worker(\.min)?\.js', \Idno\Legacy\ControllerRoute::class);

            /**
             * Files
            */
            $this->routes()->addRoute('/file/(:id)(/.*)?', \Idno\Legacy\ControllerRoute::class, true);

            /**
             * Users
            */
            $this->routes()->addRoute('/profile/([^\/]+)/?', '\Idno\Pages\User\View');
            $this->routes()->addRoute('/profile/([^\/]+)/edit/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/profile/([^\/]+)/([A-Za-z\-\/]+)+', '\Idno\Pages\User\View');
            $this->routes()->addRoute('/actor/([^\/]+)/?', '\Idno\Pages\User\View');

            /**
             * Search
            */
            $this->routes()->addRoute('/search/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/search/mentions\.json', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/tag/([^\s]+)\/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/search/users/?', \Idno\Legacy\ControllerRoute::class);

            /**
             * robots.txt
            */
            $this->routes()->addRoute('/robots\.txt', \Idno\Legacy\ControllerRoute::class);

            /**
             * The member's drafts
            */
            $this->routes()->addRoute('/drafts/?', \Idno\Legacy\ControllerRoute::class);

            /**
             * Add some services
            */
            $this->routes()->addRoute('/service/security/csrftoken/?', \Idno\Legacy\ControllerRoute::class);
            $this->routes()->addRoute('/service/geo/geocoder/?', \Idno\Legacy\ControllerRoute::class);
            // Shared inbox route is registered by the ActivityPub plugin

            // These must be loaded last
            $this->plugins = self::container()->get(Plugins::class);
            $this->themes  = self::container()->get(Themes::class);
        }

        /**
         * The database layer of this site.
         *
         * @return \Idno\Core\DataConcierge
         */
        function &db() : ?DataConcierge
        {
            return $this->db;
        }

        /**
         * The event dispatcher: triggers events and registers listeners.
         *
         * @return \Idno\Core\EventDispatcher
         */
        function &events() : ?EventDispatcher
        {
            return $this->dispatcher;
        }

        /**
         * The queue that runs events later, outside the request, by the worker.
         *
         * @return \Idno\Core\EventQueue
         */
        function &queue() : ?EventQueue
        {
            return $this->queue;
        }

        /**
         * The file store: where uploaded files and attachments are kept.
         *
         * @return \Idno\Files\FileSystem
         */
        function &filesystem() : ? \Idno\Files\FileSystem
        {
            return $this->filesystem;
        }

        /**
         * The site's logger, which honours the configured log level.
         *
         * @return \Idno\Core\Logging
         */
        function &logging() : ?Logging
        {
            return $this->logging;
        }

        /**
         * The cache, for values worth keeping between requests.
         *
         * @return \Idno\Caching\PersistentCache
         */
        function &cache() : ?\Idno\Caching\PersistentCache
        {
            return $this->cache;
        }

        /**
         * The collector that records timings and counters for the site.
         *
         * @return \Idno\Stats\StatisticsCollector
         */
        function &statistics() : ?\Idno\Stats\StatisticsCollector
        {
            return $this->statistics;
        }

        /**
         * The route table: register or look up the page for an address.
         *
         * @return \Idno\Core\PageHandler
         */
        function &routes() : ?PageHandler
        {
            return $this->routes;
        }

        /**
         * The site's configuration object, or the value of one setting.
         *
         * @param string|false $setting The name of the setting to read. Leave it out to get the whole object.
         *
         * @return \Idno\Core\Config|mixed The configuration object, or the setting's value (null when it has none).
         */
        function &config($setting = false)
        {
            if ($setting === false) {
                return $this->config;
            } else {
                return $this->config->$setting;
            }
        }

        /**
         * The syndication service: the accounts the site can post to and the posts it has sent out.
         *
         * @return \Idno\Core\Syndication
         */
        function &syndication() : ?Syndication
        {
            return $this->syndication;
        }

        /**
         * The session: who is signed in, and the messages waiting for the next page.
         *
         * @return \Idno\Core\Session
         */
        function &session() : ?Session
        {
            return $this->session;
        }

        /**
         * The plugin manager. Null until the plugins have loaded during start-up.
         *
         * @return \Idno\Core\Plugins
         */
        function &plugins() : ?Plugins
        {
            return $this->plugins;
        }

        /**
         * Hands the site its plugin manager. The manager calls this once it has loaded the plugins, before it
         * triggers `plugins/loaded`, so a listener of that event can ask for the plugins.
         *
         * @param \Idno\Core\Plugins $plugins
         */
        function setPlugins(Plugins $plugins): void
        {
            $this->plugins = $plugins;
        }

        /**
         * The theme manager.
         *
         * @return \Idno\Core\Themes
         */
        function &themes() : ?Themes
        {
            return $this->themes;
        }

        /**
         * The template engine that draws pages and fragments.
         *
         * @return \Idno\Core\Template
         */

        function &template() : ?Template
        {
            return $this->template;
        }

        /**
         * The language service that translates text. A plain one is created if none was set yet.
         *
         * @return \Idno\Core\Language
         */
        function &language() : ?Language
        {
            if (empty($this->language)) {
                $this->language = new Language();
            }

            return $this->language;
        }

        /**
         * The helper that draws signed links and forms (see Actions).
         *
         * @return \Idno\Core\Actions
         */
        function &actions() : ?Actions
        {
            return $this->actions;
        }

        /**
         * The stored record of this site, created when the site has none.
         *
         * A site has one record. When a database holds several (1.x made one for every host a request named), the one
         * named after this host is used, else the oldest, so the same one is used every time. The host is the
         * configured `url`'s, never the request's. A console process (the queue's worker, a command) never creates the
         * record, and answers null when the site has none for it. Saving the first record needs a session.
         *
         * @return Site|null
         * @throws \Idno\Exceptions\TechnicalException When a new record could not be created.
         */
        function &site_details() : ? Site
        {
            if (empty($this->site_details)) {

                $domain = $this->config()->host;

                if (!empty($domain) && !empty($this->session())) {

                    // One lookup in the usual case: a site has one record. A database with several (1.x made one for every host a request
                    // named) gives the one named after this host, else the oldest, so the same record is used every time.
                    $sites = Site::get([], [], 2);
                    $this->site_details = null;
                    if (count($sites) === 1) {
                        $this->site_details = $sites[0];
                    } elseif (count($sites) > 1) {
                        $this->site_details = Site::getOne(['domain' => $domain]) ?: null;
                        if (empty($this->site_details) && !defined('IDNO_CONSOLE')) {
                            $oldest = Site::get([], [], 1, $this->db()->countObjects(Site::class, [], 'site') - 1);
                            $this->site_details = $oldest[0] ?? $sites[0];
                        }
                    }

                    // A console process (the queue's worker, a command) takes its host from the boot `url`, which
                    // may not be the host visitors use (example.com, www.example.com): it never creates a site
                    // record. It uses the site's record when it has one for this host or only one, else it has none.
                    if (empty($this->site_details) && defined('IDNO_CONSOLE')) {
                        return $this->site_details;
                    }

                    // A record is made only for a site that has none, and never because a request named another host.
                    if (empty($this->site_details)) {

                        $this->site_details = new Site();
                        $this->site_details->domain = $domain;
                        $this->site_details->save();

                        if (empty($this->site_details)) {
                            throw new \Idno\Exceptions\TechnicalException($this->language()->_('Site entity for "%s" could not be created', [$domain]));
                        }
                    }
                }
            }

            return $this->site_details;
        }

        /**
         * Records which page is being served, so code far from the page (the icons, the embedded mode) can ask for it.
         *
         * @param \Idno\Common\Page $page
         */
        function setCurrentPage(\Idno\Common\Page $page)
        {
            $this->currentPage = $page;
        }

        /**
         * The page being served.
         *
         * @return bool|\Idno\Common\Page False when no page has been set, as on the console.
         */
        function currentPage()
        {
            if (!empty($this->currentPage)) {
                return $this->currentPage;
            }

            return false;
        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) edit
         * this entity?
         *
         * This essentially means 'can the user edit configuration about the site', generally only admins can do this.
         * A plugin can change the answer by listening to `canEdit/site`.
         *
         * @param  string $user_id Record id of the user, or empty for the signed-in one.
         * @return true|false False when nobody is signed in or the user cannot be found.
         */
        function canEdit($user_id = '')
        {
            if (!\Idno\Core\Idno::site()->session()->isLoggedOn()) {
                return false;
            }

            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }

            if ($user = \Idno\Entities\User::getByIdCached($user_id)) {

                return \Idno\Core\Idno::site()->events()->triggerEvent(
                    'canEdit/site', [
                    'object' => $this,
                    'user_id' => $user_id,
                    'user' => $user
                    ], (function () use ($user) {

                        if ($user->isAdmin()) {
                            return true;
                        }

                        return false;
                    })()
                );

            }

            return false;
        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) publish
         * content on the site?
         *
         * Local members can publish unless they are read-only. A remote user never can. A plugin can change the answer by
         * listening to `canWrite/site`.
         *
         * @param  string $user_id Record id of the user, or empty for the signed-in one.
         * @return true|false False when nobody is signed in or the user cannot be found.
         */
        function canWrite($user_id = '')
        {
            if (!\Idno\Core\Idno::site()->session()->isLoggedOn()) {
                return false;
            }

            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }

            if ($user = \Idno\Entities\User::getByIdCached($user_id)) {

                // Make site level canWrite extensible
                return \Idno\Core\Idno::site()->events()->triggerEvent(
                    'canWrite/site', [
                    'object' => $this,
                    'user_id' => $user_id,
                    'user' => $user
                    ], (function () use ($user) {

                        // Remote users can't ever create anything :( - for now
                        if ($user instanceof \Idno\Entities\RemoteUser) {
                            return false;
                        }

                        // But local users can
                        if ($user instanceof \Idno\Entities\User) {
                            if (empty($user->read_only)) {
                                return true;
                            }
                        }

                        return false;

                    })()
                );
            }

            return false;
        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) view
         * this entity?
         *
         * Always returns true at the moment, but might be a good way to build
         * walled garden functionality.
         *
         * @param  string $user_id
         * @return true|false
         */
        function canRead($user_id = '')
        {
            return true;
        }

        /**
         * The icons of the site, for tab icons, home screen icons and the web manifest.
         *
         * The built-in logo comes in several sizes under `defaults`, and the page being served can add its own under
         * `page`. Listeners of `site/icons` can change the whole set.
         *
         * @return array<string,array<string,string>> Icon name to address, grouped by source.
         */
        function getSiteIcons() : array
        {
            $icons = [];

            // Set our defaults (TODO: Set these cleaner, perhaps through the template system)
            $icons['defaults'] = [
                'default'     => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k.png',
                'default_16'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_16.png',
                'default_32'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_32.png',
                'default_36'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_36.png',
                'default_48'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_48.png',
                'default_64'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_64.png',
                'default_96'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_96.png',

                // Apple logos
                'default_57'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/apple-icon-57x57.png',
                'default_72'  => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/apple-icon-72x72.png',
                'default_114' => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/apple-icon-114x114.png',
                'default_144' => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/apple-icon-144x144.png',

                'default_192' => \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k_192.png',
            ];

            // If we're on a page, see if that has a specific icon
            if ($page = \Idno\Core\Idno::site()->currentPage()) {
                if ($page_icons = $page->getIcon()) {
                    $icons['page'] = $page_icons;
                }
            }

            // Now, return a list of icons, but pass it through an event hook to override
            return $this->events()->triggerEvent('site/icons', ['object' => $this], $icons);
        }

        /**
         * Is this site being run in embedded mode? Hides the navigation bar, maybe more.
         *
         * A page asked for with `?embedded` turns the mode on for the rest of the session, and `?unembed` turns it off.
         * Needs a current page, so it is for web requests only.
         *
         * @return bool
         */
        function embedded()
        {
            if (site()->currentPage()->getInput('unembed')) {
                $_SESSION['embedded'] = false;

                return false;
            }
            if (!empty($_SESSION['embedded'])) {
                return true;
            }
            if (site()->currentPage()->getInput('embedded')) {
                $_SESSION['embedded'] = true;

                return true;
            }

            return false;
        }

        /**
         * Applies any update steps that are due: when the stored `update_version` is older than this build, it triggers the
         * `upgrade` event with the old and new version, and on success stores the new version. A listener that returns
         * false makes it log an error and try again on the next request.
         */
        function upgrade()
        {
            $last_update = 0;
            if (!empty($this->config()->update_version)) {
                $last_update = $this->config()->update_version;
            }
            $machine_version = Version::build();

            if ($last_update < $machine_version) {

                if ($this->events()->triggerEvent(
                    'upgrade', [
                    'last_update' => $last_update,
                    'new_version' => $machine_version
                    ]
                )
                ) {

                    // Save updated
                    $this->config()->update_version = $machine_version;
                    $this->config()->save();

                    $this->logging()->info("Idno upgraded from $last_update to $machine_version");
                } else {
                    $this->logging()->error("There was a problem applying an update.");
                }
            }
        }

        /**
         * The site holds live services, so none of it is serialised.
         *
         * @return array Always empty.
         */
        function __sleep()
        {
            return [];
        }

        /**
         * The running site: the object the rest of the legacy code asks for its services.
         *
         * @return \Idno\Core\Idno|null Null before the site has started.
         */
        static function &site() : ?Idno
        {
            return self::$site;
        }

        /**
         * Sets the service container the legacy services are fetched from.
         * Called by \Idno\Legacy\LegacyBootstrap before the site is constructed.
         *
         * @param \Psr\Container\ContainerInterface $c
         */
        public static function setContainer(\Psr\Container\ContainerInterface $c): void
        {
            self::$container = $c;
        }

        /**
         * Returns the service container. New code should have its services injected
         * rather than fetching them from here.
         *
         * @return \Psr\Container\ContainerInterface
         * @throws \LogicException When the container has not been set, which means Idno was not started through the kernel.
         */
        public static function container(): \Psr\Container\ContainerInterface
        {
            if (self::$container === null) {
                throw new \LogicException('The service container has not been set: boot Idno through \Idno\Kernel.');
            }

            return self::$container;
        }

        /**
         * Is an import running in this process? What an import brings in is history, not news: while it
         * runs, nothing is federated, syndicated, sent as a webmention or pinged to a hub for it. Every place
         * that would announce a post asks this (Idno\Portability\ImportMode is the flag).
         *
         * @return bool
         */
        public static function importInProgress(): bool
        {
            return self::container()->get(\Idno\Portability\ImportMode::class)->active();
        }

        /**
         * Is this process doing something that other servers and syndication targets are not told about post by post? An import brings in history, not
         * news; the removal of an account is announced once (the account's followers are sent one `Delete` of the actor when it is closed). Every place that
         * would announce a post, or its deletion, asks this: importInProgress() and AccountContent::removalInProgress() are its two reasons.
         *
         * @return bool
         */
        public static function announcementsSuppressed(): bool
        {
            return self::importInProgress() || \Idno\Core\AccountContent::removalInProgress();
        }

        /**
         * Builds a component from a class name that a setting or a plugin supplies, falling back to a default.
         *
         * The name is tried as a full class name, then as a name inside $defaultClassNameBase. The class must extend
         * $expectedBaseClass. If neither works, the default is used (when it fits the same base class).
         *
         * @param string $className            Class name of component, either partial or full namespace
         * @param string $expectedBaseClass    Class type to verify newly created component against
         * @param string $defaultClassNameBase Namespace to try the name in when it is not a full class name
         * @param string|object|null $defaultClass The class name, or an object, to use when nothing else fits
         * @return object|null The component, or null when neither the name nor the default fits.
         */
        public function componentFactory($className, $expectedBaseClass = "Idno\\Common\\Component" , $defaultClassNameBase = "Idno\\Core\\", $defaultClass = null)
        {

            $component = null;

            // Try full namespace
            if (!empty($className) && class_exists($className)) {
                if (is_subclass_of($className, $expectedBaseClass)) {
                    $class = $className;
                }
            }

            // Attempt base class creation
            if (empty($class)) {
                if (class_exists($defaultClassNameBase . $className)) {
                    $class = $defaultClassNameBase . $className;
                }
            }

            // Now try and create it
            if (!empty($class)) {
                if (is_subclass_of($class, $expectedBaseClass)) {
                    $component = new $class();
                }
            }

            // Do we have a class yet? otherwise try a default
            if (empty($component)) {

                if (!empty($defaultClass)) {

                    if (is_string($defaultClass)) {
                        $component = new $defaultClass();
                    } else {
                        $component = $defaultClass;
                    }

                    // validate
                    if (!is_subclass_of($component, $expectedBaseClass)) {
                            $component = null;
                    }
                }
            }

            return $component;
        }

        /**
         * The human readable version of this Idno, such as `2.0.0-dev` (see Version).
         *
         * @return boolean|string
         */
        public function getVersion()
        {
            return Version::version();
        }
    }

    /**
     * Helper function that returns the current site object
     *
     * @deprecated Use \Idno\Core\Idno::site()
     * @return     \Idno\Core\Idno $site
     */
    function &site() : Idno
    {
        return \Idno\Core\Idno::site();
    }
}
