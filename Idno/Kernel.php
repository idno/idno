<?php

declare(strict_types=1);

namespace Idno;

use Idno\Config\BootConfig;
use Idno\Http\Client\HttpClientFactory;
use Idno\Http\TrustedProxies;
use Idno\Identity\SiteAddresses;
use Idno\Kernel\CacheDirResolver;
use Idno\Kernel\CodeFingerprint;
use Idno\Kernel\Compiler\PluginCommandPass;
use Idno\Kernel\Compiler\PluginContributionsPass;
use Idno\Kernel\Compiler\PluginIsolationPass;
use Idno\Kernel\Compiler\PluginListenerPass;
use Idno\Kernel\DoctrineTrimPass;
use Idno\Kernel\InstalledPlugin;
use Idno\Kernel\InstalledPlugins;
use Idno\Kernel\MessengerTrimPass;
use Idno\Kernel\PluginAutoloader;
use Idno\Kernel\TwigTrimPass;
use Idno\Legacy\LegacyBootstrap;
use Idno\Upgrade\SchemaGate;
use Idno\Upgrade\SchemaStatus;
use Idno\Upgrade\UpgradePage;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * The Symfony kernel every Idno request and console command runs on.
 *
 * It builds the service container, keeps the compiled container in a cache directory that
 * changes whenever the code or the installed plugins change, and then boots the legacy
 * application (the older singleton services and page classes) once it is safe to: the site
 * has a configuration and the database schema is ready. The entry points build it with
 * `Kernel::fromGlobals()`. A test that needs only the container builds one with
 * `new Kernel('test', true, bootLegacy: false)`.
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private ?string $baseDir = null;
    private ?string $cacheDir = null;
    private bool $legacyBooted = false;
    private bool $legacyBooting = false;
    private bool $stepRequest = false;
    private bool $installed = true;

    /** @var list<InstalledPlugin>|null */
    private ?array $installedPlugins = null;

    /**
     * Makes a kernel for an environment; nothing is built until it is booted.
     *
     * @param bool $bootLegacy false builds the container only: boot() never starts the legacy application
     *                         and never asks the schema gate. Tests and tools that need services alone use it.
     */
    public function __construct(string $environment, bool $debug, private readonly bool $bootLegacy = true)
    {
        parent::__construct($environment, $debug);
    }

    /**
     * The kernel the entry points (index.php, Idno/start.php, bin/console) run: environment
     * from APP_ENV (default "prod"), debug from APP_DEBUG ("1", "true", "on", "yes" are
     * true; anything else, or unset, is false). Both are read from $_SERVER.
     */
    public static function fromGlobals(): self
    {
        $environment = $_SERVER['APP_ENV'] ?? '';
        $debug = $_SERVER['APP_DEBUG'] ?? false;

        return new self(
            is_string($environment) && $environment !== '' ? $environment : 'prod',
            filter_var($debug, FILTER_VALIDATE_BOOLEAN)
        );
    }

    /**
     * Whether boot() would boot the legacy application (false for a kernel built with
     * bootLegacy: false, which never asks the schema gate either).
     */
    public function bootsLegacy(): bool
    {
        return $this->bootLegacy;
    }

    /**
     * Whether boot() has booted the legacy application: false before boot(), in a kernel built
     * with bootLegacy: false, and while the schema gate is closed.
     */
    public function legacyBooted(): bool
    {
        return $this->legacyBooted;
    }

    /**
     * Whether boot() is booting the legacy application right now: true while the legacy
     * application builds its services, loads the plugins and runs the events of its own boot
     * (`plugins/loaded`, `user/auth/request`, `upgrade`), before legacyBooted() is true.
     */
    public function legacyBooting(): bool
    {
        return $this->legacyBooting;
    }

    /**
     * Whether the site has a configuration (a configuration file, or a database named by the
     * environment): true before boot() and in a kernel built with bootLegacy: false, which does not
     * ask. On a site that has none the legacy application is not booted and the schema gate is not
     * asked: web requests get the installer from Idno\Install\InstallGateListener, and the console
     * offers `idno:install`.
     */
    public function installed(): bool
    {
        return $this->installed;
    }

    /**
     * The directory that holds index.php, config/ and IdnoPlugins/ (the parent of this file's directory).
     */
    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    /**
     * Removes the console commands and the request listener DoctrineBundle registers that Idno
     * does not use (see DoctrineTrimPass), and the Messenger command that creates tables (see
     * MessengerTrimPass), and what TwigBundle registers that Idno does not use (see TwigTrimPass). Leaves out a plugin that would
     * change the site while it is off (see PluginContributionsPass) or whose services cannot be wired (see PluginIsolationPass), and gives a plugin's listeners to the
     * dispatcher through the plugin's on-switch (see PluginListenerPass) and keeps its commands for the console while it is on (see PluginCommandPass).
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new DoctrineTrimPass());
        $container->addCompilerPass(new MessengerTrimPass());
        // After the bundle's extension pass (priority 10), which tags the extensions this pass removes, and before the pass that
        // collects the loaders and the one that collects the extensions (priority 0)
        $container->addCompilerPass(new TwigTrimPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 9);
        // After Symfony's autoconfiguration and #[AsDecorator] (priority 100), before any pass collects tagged services (32 and lower)
        // and before Symfony applies decorations (its optimisation passes).
        $container->addCompilerPass(new PluginContributionsPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
        // After autowiring has recorded its errors on the definitions, and before the passes that collect listeners, commands and
        // controllers (priority 0); what earlier collectors put into core services it takes out itself.
        $container->addCompilerPass(new PluginIsolationPass(), PassConfig::TYPE_BEFORE_REMOVING, 100);
        // After the isolation, before Symfony registers the listeners (priority 0): a plugin's listeners hear only while it is on, and a
        // listener of an event's earlier name hears it under its name of today.
        $container->addCompilerPass(new PluginListenerPass(), PassConfig::TYPE_BEFORE_REMOVING, 50);
        // Also before Symfony collects the commands (priority 0): a plugin's commands are kept out of its loader, and offered only while the plugin is on.
        $container->addCompilerPass(new PluginCommandPass(), PassConfig::TYPE_BEFORE_REMOVING, 50);
    }

    /**
     * Boots the container, then, in a kernel that boots the legacy application: stops there for a site
     * with no configuration (installed() is false; nothing connects and the legacy application is not
     * booted), otherwise asks the schema gate, and boots the legacy application only when the gate is open. With the gate closed (the database
     * needs creating or upgrading) the legacy application is NOT booted: no Idno::site(), no
     * session; web requests get the upgrade page from Idno\Upgrade\UpgradeGateListener, and the
     * console runs without the legacy commands. Once a kernel has booted the legacy application in
     * this process, the gate is not asked again.
     */
    public function boot(): void
    {
        // Plugins outside the checkout are loaded by their own autoloader, before the container is built or loaded.
        PluginAutoloader::register($this->installedPlugins());
        parent::boot();
        // A bad setting stops the boot here, whichever entry point built the kernel.
        $boot = $this->getContainer()->get(BootConfig::class)->all();
        HttpClientFactory::assertBootConfig($boot);
        TrustedProxies::apply($boot);
        // (the same for the addresses the site had before: an entry that is no address is refused here, not found out when a link to it fails)
        SiteAddresses::previousFromConfig($boot);

        if (!$this->bootLegacy) {
            return;
        }
        $container = $this->getContainer();
        $bootstrap = $container->get(LegacyBootstrap::class);
        if (!$bootstrap->installed()) {
            $this->installed = false;
            $this->legacyBooted = false;

            return;
        }
        if (!$bootstrap->bootedInThisProcess()) {
            $gate = $container->get(SchemaGate::class);
            // Closed: the legacy application must not boot. Unreachable: it boots to show its
            // database error page, except for an upgrade step, which answers for itself (the
            // connection failure is final, see ConnectFailureIsFinal).
            if ($gate->closed() || ($this->stepRequest && $gate->status() === SchemaStatus::Unreachable)) {
                $this->legacyBooted = false;

                return;
            }
        }
        $this->legacyBooting = true;
        try {
            $bootstrap->boot();
        } finally {
            $this->legacyBooting = false;
        }
        $this->legacyBooted = true;
    }

    /**
     * Notes whether the main request is an upgrade step (UpgradePage::isStepRequest()) before the
     * kernel boots: boot() does not boot the legacy application for it while the database is
     * unreachable, so the step can answer 503 itself.
     */
    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        if ($type === HttpKernelInterface::MAIN_REQUEST) {
            $this->stepRequest = UpgradePage::isStepRequest($request);
        }

        return parent::handle($request, $type, $catch);
    }

    /**
     * Shuts the kernel down and forgets what boot() decided, so the next boot() asks again
     * whether the site is installed and whether the schema gate is open.
     */
    public function shutdown(): void
    {
        parent::shutdown();
        $this->legacyBooted = false;
        $this->installed = true;
    }

    /**
     * "<cache base>/<env>/<build>-<key>". The key hashes the code fingerprint of the
     * container's input files together with the project directory's real path, so that
     * overwriting the files, or changing code without changing the build number, never
     * reuses a container compiled from different code, and two installs sharing one cache
     * base (IDNO_CACHE_DIR) never share a container: it holds the project directory's
     * absolute path, and so reads that install's config.ini. The fingerprint covers the installed plugins' controllers,
     * services and commands.
     */
    public function getCacheDir(): string
    {
        if ($this->cacheDir !== null) {
            return $this->cacheDir;
        }

        $projectDir = $this->getProjectDir();
        $realProjectDir = realpath($projectDir);
        $key = substr(sha1(CodeFingerprint::compute($projectDir, $this->installedPlugins()) . "\0" . ($realProjectDir !== false ? $realProjectDir : $projectDir)), 0, 12);

        return $this->cacheDir = $this->baseDir() . '/' . $this->environment . '/' . $this->buildNumber() . '-' . $key;
    }

    /**
     * The plugins whose code is on disk (InstalledPlugins::discover(), from the boot configuration), found once per kernel.
     *
     * @return list<InstalledPlugin> The plugins found on disk, enabled or not
     */
    private function installedPlugins(): array
    {
        return $this->installedPlugins ??= InstalledPlugins::discover($this->getProjectDir());
    }

    /**
     * Where the kernel's own log files go: the "log" directory under the same base as the cache
     * (see CacheDirResolver).
     */
    public function getLogDir(): string
    {
        return $this->baseDir() . '/log';
    }

    /**
     * The "build" value from version.idno, or "dev" if it cannot be read.
     */
    private function buildNumber(): string
    {
        $file = $this->getProjectDir() . '/version.idno';
        $version = is_file($file) ? @parse_ini_file($file) : false;
        $build = is_array($version) ? ($version['build'] ?? '') : '';

        return is_scalar($build) && (string) $build !== '' ? (string) $build : 'dev';
    }

    /**
     * The directory the cache and the log directories sit under, worked out once from the project directory.
     */
    private function baseDir(): string
    {
        if ($this->baseDir !== null) {
            return $this->baseDir;
        }

        return $this->baseDir = CacheDirResolver::fromEnvironment($this->getProjectDir());
    }
}
