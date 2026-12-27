<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Psr\Container\ContainerInterface;

/**
 * Boots the legacy Idno application inside the kernel: it registers the fatal-error page, loads the compatibility shims, hands the container to
 * the legacy singleton and constructs the core components (the site, accounts, administration, webfinger, webmention, WebSub, link previews).
 *
 * The console (`bin/console`, which defines `IDNO_CONSOLE`) builds only the core components. The fatal-error page, the subdirectory
 * detection and the shims are for web requests, so the console skips them.
 */
final class LegacyBootstrap
{
    private bool $booted = false;

    /** Takes the container that is handed to the legacy singleton when it boots. */
    public function __construct(private readonly ContainerInterface $container)
    {
    }

    /**
     * Idempotent per process: the legacy application is a process-wide singleton
     * (Idno::site(), Idno::container(), constants, shutdown functions), so once any
     * kernel has booted it, booting again from this or another kernel does nothing and
     * leaves the first container in place. (The configuration check still comes first;
     * it changes nothing.)
     *
     * @throws NotInstalledException when there is no configuration yet
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->ensureInstalled();

        if ($this->bootedInThisProcess()) {
            $this->booted = true;

            return;
        }

        $console = defined('IDNO_CONSOLE');

        if (!$console) {
            FatalErrorPage::register();
            $this->defineSubdirectory();

            // Set time limit if we're using less
            if (ini_get('max_execution_time') < 120 && ini_get('safe_mode')) {
                set_time_limit(120);
            }

            // Shims
            require_once dirname(__DIR__) . '/shims.php';
        }

        \Idno\Core\Idno::setContainer($this->container);

        // Init main system classes
        new \Idno\Core\Idno();
        new \Idno\Core\Account();
        new \Idno\Core\Admin();
        new \Idno\Core\Webfinger();
        new \Idno\Core\Webmention();
        new \Idno\Core\WebSub();
        // The link preview listens for an event the queue runs in the worker (the console) too.
        new \Idno\Core\LinkPreview();
        // ... and so does the context of a reply
        new \Idno\Core\ReplyContext();

        $this->booted = true;
    }

    /**
     * The check that comes before everything else at boot, the schema gate included: a site with no
     * configuration yet has nothing to connect to.
     *
     * @throws NotInstalledException when there is no configuration yet
     */
    public function ensureInstalled(): void
    {
        if (!$this->installed()) {
            throw new NotInstalledException('Idno is not installed: no config.ini or config.json was found.');
        }
    }

    /**
     * Whether the site has a configuration: a configuration file, or a database named by the environment.
     */
    public function installed(): bool
    {
        return !$this->container->get(BootConfig::class)->isDefault();
    }

    /**
     * Whether a kernel has booted the legacy application in this process already (it is a
     * process-wide singleton): then the schema gate was open, and is not asked again.
     */
    public function bootedInThisProcess(): bool
    {
        return \Idno\Core\Idno::site() !== null;
    }

    /**
     * Works out whether the site runs in a subdirectory of its host (such as `https://example.com/idno/`) from the script's path, and defines
     * `IDNO_SUBDIRECTORY` (and the older `KNOWN_SUBDIRECTORY`) to that path without the slashes. Nothing is defined for a site at the root,
     * or under the unit tests.
     */
    private function defineSubdirectory(): void
    {
        if (!defined('IDNO_UNIT_TEST')) {
            if (!empty($_SERVER['PHP_SELF'])) {
                if ($subdir = dirname($_SERVER['PHP_SELF'])) {
                    if ($subdir != DIRECTORY_SEPARATOR) {
                        if (substr($subdir, -1) == DIRECTORY_SEPARATOR) {
                            $subdir = substr($subdir, 0, -1);
                        }
                        if (substr($subdir, 0, 1) == DIRECTORY_SEPARATOR) {
                            $subdir = substr($subdir, 1);
                        }
                        $subdir = str_replace(DIRECTORY_SEPARATOR, '/', $subdir);
                        define('IDNO_SUBDIRECTORY', $subdir);
                        if (!defined('KNOWN_SUBDIRECTORY')) {
                            define('KNOWN_SUBDIRECTORY', IDNO_SUBDIRECTORY);
                        }
                    }
                }
            }
        }
    }
}
