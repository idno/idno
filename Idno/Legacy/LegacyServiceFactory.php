<?php

// No strict_types here, on purpose: these methods pass configuration values to PHP
// functions exactly as Idno::init() did (e.g. strtolower() on an unset "database"), and
// strict mode would turn those coercions into TypeErrors.

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Core\Idno;

/**
 * Builds the legacy services for the Symfony container.
 *
 * Each method holds the construction logic that used to live in Idno\Core\Idno::init()
 * (or registerPages()) for one service, and is named after the Idno::site() accessor that
 * returns it. The services are lazy, so each method runs at the moment Idno::init() first
 * fetches the service, which is the moment the service used to be constructed: Idno::$site
 * is already set, and the services fetched before it already exist.
 *
 * Return types are nullable where componentFactory() is used: as before, a component
 * that cannot be built leaves the service null.
 */
final class LegacyServiceFactory
{
    /**
     * The services db() builds RepositoryDataConcierge from on a MySQL or SQLite site, as service
     * closures: nothing is fetched unless db() needs it, and the record store, the repository and the
     * logger only when the adapter first uses them (they need services Idno::init() builds after db()).
     *
     * @param (\Closure(): \Doctrine\DBAL\Connection)|null          $connection the `database_connection` service
     * @param (\Closure(): \Idno\Storage\RecordStore)|null          $recordStore the record store service, which the SQL adapter reads and writes records through
     * @param (\Closure(): \Idno\Storage\EntityRepository)|null     $repository the entity repository service, which the SQL adapter loads and saves entities through
     * @param (\Closure(): \Psr\Log\LoggerInterface)|null           $logger     the site's logger (Idno\Core\Logging)
     * @param (\Closure(): \Idno\Storage\Files\FileStore)|null      $fileStore  the FileStore service, which the filesystem() service serves
     * @param (\Closure(): \Symfony\Component\Messenger\MessageBusInterface)|null $messageBus the bus queued events are sent on, which queue() sends them with
     * @param (\Closure(): \Psr\Cache\CacheItemPoolInterface)|null $cachePool the cache pool, which cache() serves
     * @param (\Closure(): \Idno\Security\NativeSession)|null     $nativeSession the owner of PHP's session, which the db() service installs its session handler through
     */
    public function __construct(
        private readonly ?\Closure $connection = null,
        private readonly ?\Closure $recordStore = null,
        private readonly ?\Closure $repository = null,
        private readonly ?\Closure $logger = null,
        private readonly ?\Closure $fileStore = null,
        private readonly ?\Closure $messageBus = null,
        private readonly ?\Closure $cachePool = null,
        private readonly ?\Closure $nativeSession = null,
    )
    {
    }

    /**
     * The legacy route table: the patterns of the pages the legacy router can serve, which core and plugins fill in as they boot.
     */
    public function routes(): \Idno\Core\PageHandler
    {
        return new \Idno\Core\PageHandler();
    }

    /**
     * The legacy event dispatcher, on the kernel's own dispatcher, so that one listener list holds the listeners the legacy application adds
     * and the container's (`#[AsEventListener]`), under the same names. In debug mode the kernel's `event_dispatcher` is Symfony's tracing
     * dispatcher, which decorates the plain one (`debug.event_dispatcher.inner`): the legacy events go to the plain one, the container's
     * listeners are added to it through the tracer, and the tracer sees the kernel's events only. Tracing every legacy event kept tens of
     * megabytes and made each event many times slower.
     *
     * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface      $kernelDispatcher `event_dispatcher` (built first, with the container's listeners)
     * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface|null $inner            `debug.event_dispatcher.inner` in debug mode, else null
     */
    public function events(
        \Symfony\Component\EventDispatcher\EventDispatcherInterface $kernelDispatcher,
        ?\Symfony\Component\EventDispatcher\EventDispatcherInterface $inner = null,
    ): \Idno\Core\EventDispatcher
    {
        return new \Idno\Core\EventDispatcher($inner ?? $kernelDispatcher);
    }

    /**
     * The site's settings: the boot configuration with the settings stored in the database loaded over it.
     */
    public function config(BootConfig $bootConfig): \Idno\Core\Config
    {
        return new \Idno\Core\Config($bootConfig);
    }

    /**
     * The site's database service. A MySQL, MariaDB or SQLite site gets the adapter over the storage layer; a database class a plugin supplies is built by name.
     * An Elastic Beanstalk site takes its connection details from the environment. Throws a `\LogicException` for a MongoDB site, which the schema gate keeps from booting.
     */
    public function db(): ?\Idno\Core\DataConcierge
    {
        $site   = Idno::site();
        $config = $site->config();

        switch (trim(strtolower($config->database))) {
            case 'beanstalk-mysql': // A special instance of MYSQL designed for use with Amazon Elastic Beanstalk
                $config->dbhost = $_SERVER['RDS_HOSTNAME'];
                $config->dbuser = $_SERVER['RDS_USERNAME'];
                $config->dbpass = $_SERVER['RDS_PASSWORD'];
                $config->dbport = $_SERVER['RDS_PORT'];
                if (empty($config->dbname)) {
                    $config->dbname = $_SERVER['RDS_DB_NAME'];
                }
                return $this->repositoryDataConcierge('mysql', $config);
        }

        // What any other value means is decided in one place (ConnectionParameters::driverFamily(),
        // which the DBAL connection and the record store use too): 'mysql' and 'sqlite' are served
        // by the storage layer, and so is a name that is no loadable backend class (componentFactory()
        // fell back to the old MySQL backend for it, so such a site has always run on MySQL); a loadable backend class (driverFamily()
        // 'other') is built by componentFactory() as before, so it needs no fallback class.
        $family = \Idno\Storage\ConnectionParameters::driverFamily(['database' => $config->database]);
        if ($family === 'mysql' || $family === 'sqlite') {
            return $this->repositoryDataConcierge($family, $config);
        }
        if ($family === 'mongo') {
            // The schema gate keeps the legacy application from booting on such a site; this is only
            // reached by code that builds the service anyway.
            throw new \LogicException(\Idno\Upgrade\PublicMessage::mongoRetired()->text);
        }

        return $site->componentFactory($config->database, "Idno\\Core\\DataConcierge", "Idno\\Data\\");
    }

    /**
     * The db() service of a MySQL or SQLite site. Fetches the DBAL connection (which does not connect
     * by itself); RepositoryDataConcierge connects when it is constructed.
     */
    private function repositoryDataConcierge(string $family, \Idno\Core\Config $config): RepositoryDataConcierge
    {
        if ($this->connection === null || $this->recordStore === null || $this->repository === null || $this->logger === null || $this->nativeSession === null) {
            throw new \LogicException('LegacyServiceFactory needs the connection, record store, repository, logger and session-owner services to build the db() service of an SQL site.');
        }

        return new RepositoryDataConcierge(
            $family,
            ($this->connection)(),
            $this->recordStore,
            $this->repository,
            $this->logger,
            $config->dbname === null ? null : (string) $config->dbname,
            $this->nativeSession,
        );
    }

    /**
     * The legacy filesystem. With no `filesystem` setting a database backend class that supplies its
     * own (`db()->getFilesystem()`) is used. Otherwise an empty or `local` setting with an `uploadpath` is a FlysystemFileSystem over
     * the FileStore (a local directory, or S3 for an `s3://` upload path); any other value names a
     * filesystem class, which falls back to the FlysystemFileSystem when it cannot be built; with no
     * `uploadpath` there is none (null).
     */
    public function filesystem(): ?\Idno\Files\FileSystem
    {
        $site   = Idno::site();
        $config = $site->config();

        switch ($config->filesystem) {
            case 'local':
                return $this->flysystemFilesystem($config);
            default:
                if (empty($config->filesystem)) {
                    if ($fs = $site->db()->getFilesystem()) {
                        return $fs;
                    }

                    return $this->flysystemFilesystem($config);
                }

                return $site->componentFactory($config->filesystem, "Idno\\Files\\FileSystem", "Idno\\Files\\", $this->flysystemFilesystem($config));
        }
    }

    /**
     * A FlysystemFileSystem over the FileStore, or null with no upload path or no file store to serve it.
     */
    private function flysystemFilesystem(\Idno\Core\Config $config): ?FlysystemFileSystem
    {
        $uploadPath = (string) $config->uploadpath;
        if (trim($uploadPath, ' /') === '' || $this->fileStore === null) {
            return null;
        }
        $logger = $this->logger;
        if ($logger === null) {
            return null;
        }

        return new FlysystemFileSystem(
            $this->fileStore,
            $logger,
            str_starts_with(trim($uploadPath), 's3://') ? '' : rtrim(trim($uploadPath), '/') . '/'
        );
    }

    /**
     * The site's logger, over the container's one. Throws a `\LogicException` when the legacy application has not booted, because the logger reads the site's settings.
     */
    public function logging(\Psr\Log\LoggerInterface $logger): \Idno\Core\Logging
    {
        // Logging reads the site's config, so it needs Idno::$site. Psr\Log\LoggerInterface
        // autowires to this service, which makes it easy to ask for it too early.
        if (Idno::site() === null) {
            throw new \LogicException(
                'The logger needs the legacy application, which has not booted yet. '
                . 'Usual causes: the kernel was built with bootLegacy: false, or a service that takes '
                . 'Psr\\Log\\LoggerInterface is being built during kernel boot (for example by a kernel.request listener).'
            );
        }

        return new \Idno\Core\Logging($logger);
    }

    /**
     * The legacy session service.
     */
    public function session(): \Idno\Core\Session
    {
        return new \Idno\Core\Session();
    }

    /**
     * The service that makes and checks the form tokens and action links.
     */
    public function actions(): \Idno\Core\Actions
    {
        return new \Idno\Core\Actions();
    }

    /**
     * The site's template engine: the class the `template` setting names, else the default. The old Twig-rendering template class is gone, so a site that still names it gets the default.
     * The default one shares the container's registry of what plugins and themes add.
     */
    public function template(): ?\Idno\Core\Template
    {
        $setting = Idno::site()->config()->template;
        // The template class that rendered Twig files is gone: a site that names it gets the default one
        if (is_string($setting) && preg_match('/^\\\\?(Idno\\\\Core\\\\)?HybridTwigTemplate$/i', $setting)) {
            $setting = '';
        }
        $template = Idno::site()->componentFactory($setting, \Idno\Core\Template::class, "Idno\\Core\\", \Idno\Core\DefaultTemplate::class);
        if ($template instanceof \Idno\Core\DefaultTemplate) {
            // The site's template keeps what plugins and themes register in the container's registry
            $template->useSlots(Idno::container()->get(\Idno\Templating\SlotRegistry::class));
        }

        return $template;
    }

    /**
     * The translation service.
     */
    public function language(): \Idno\Core\Language
    {
        return new \Idno\Core\Language();
    }

    /**
     * The service that posts to other sites (syndication).
     */
    public function syndication(): \Idno\Core\Syndication
    {
        return new \Idno\Core\Syndication();
    }

    /**
     * The site's event queue, over Symfony Messenger. Whether events are queued for a worker or run at once is decided each time one is queued, from the `event_queue` setting.
     */
    public function queue(): ?\Idno\Core\EventQueue
    {
        // The adapter over Messenger, whatever `event_queue` says: the setting only decides, at each
        // call, whether events are sent to the queue or run at once (see MessengerEventQueue). The
        // session, the event dispatcher and the logger do not exist yet when the queue is built, so
        // they are read when they are used.
        if ($this->messageBus === null) {
            throw new \LogicException('The queue is built from the container\'s message bus.');
        }

        return new MessengerEventQueue(
            $this->messageBus,
            static fn (): ?string => Idno::site()->config()->event_queue ?? null,
            static function (): ?string {
                $uuid = Idno::site()->session()->currentUserId();

                return $uuid ?: null;
            },
            static fn (string $event, array $data): mixed => Idno::site()->events()->triggerEvent($event, $data),
            new LateLogger(static fn (): \Psr\Log\LoggerInterface => Idno::site()->logging()),
        );
    }

    /**
     * The statistics collector the site names, else one that records nothing.
     */
    public function statistics(): ?\Idno\Stats\StatisticsCollector
    {
        return Idno::site()->componentFactory(Idno::site()->config()->statistics_collector, "Idno\\Stats\\StatisticsCollector", "Idno\\Stats\\", "Idno\\Stats\\DummyStatisticsCollector");
    }

    /**
     * The site's one cache pool (Psr\Cache\CacheItemPoolInterface): a filesystem pool namespaced by
     * the site's host, in the directory Idno\Cache\CachePoolFactory chooses. Fetched at first use
     * of the cache, by which time the configuration exists.
     */
    public function cachePool(BootConfig $bootConfig, string $projectDir): \Psr\Cache\CacheItemPoolInterface
    {
        $pool = \Idno\Cache\CachePoolFactory::create(
            $bootConfig->all(),
            \Idno\Kernel\CacheDirResolver::fromEnvironment($projectDir),
            (string) Idno::site()->config()->host
        );

        return $this->warnWhenDisabled($pool);
    }

    /**
     * Says, once (the pool is a shared service), that the cache is disabled because no directory was usable.
     */
    public function warnWhenDisabled(\Psr\Cache\CacheItemPoolInterface $pool): \Psr\Cache\CacheItemPoolInterface
    {
        if ($pool instanceof \Symfony\Component\Cache\Adapter\NullAdapter) {
            Idno::site()->logging()->warning('No usable directory for the cache: the cache is disabled. Set "cachepath" to a directory only the web server user can write to.');
        }

        return $pool;
    }

    /**
     * Idno::site()->cache(): the old cache API over the pool, which is fetched at first use (this
     * runs in Idno::init(), before the logger exists). The removed `cache` setting, if a site still
     * has one, is ignored with one warning, written when the cache is first used.
     */
    public function cache(): ?\Idno\Caching\PersistentCache
    {
        $pool = $this->cachePool ?? throw new \LogicException('The cache is built from the container\'s cache pool.');
        $ignored = Idno::site()->config()->cache;
        $warned = false;

        return new \Idno\Caching\PersistentCache(static function () use ($pool, $ignored, &$warned): \Psr\Cache\CacheItemPoolInterface {
            if (!$warned && is_string($ignored) && $ignored !== '') {
                $warned = true;
                Idno::site()->logging()->warning('The "cache" setting (' . substr(preg_replace('/[[:cntrl:]]/', '?', $ignored), 0, 100) . ') is ignored: Idno has one cache.');
            }

            return $pool();
        });
    }

    /**
     * The plugin registry.
     */
    public function plugins(): \Idno\Core\Plugins
    {
        return new \Idno\Core\Plugins();
    }

    /**
     * The theme registry.
     */
    public function themes(): \Idno\Core\Themes
    {
        return new \Idno\Core\Themes();
    }
}
