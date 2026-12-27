<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Kernel;
use Idno\Kernel\BrokenPlugins;
use Idno\Kernel\PluginGate;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Whether a plugin is on, from the legacy application: false while this kernel has not booted it (the installer, the upgrade, a closed schema gate),
 * false while it is booting and has not yet loaded the plugins (the answer is real from `plugins/loaded` on, so a plugin hears that event,
 * `user/auth/request` and `upgrade`), false for a plugin whose code did not load (`BrokenPlugins`), else whether the legacy loader loaded it (`Plugins::get()`: the list
 * `Plugins::init()` filled from `plugins`, `alwaysplugins` and `prerequisiteplugins`, less `antiplugins`), never the configuration's lists.
 *
 * The first time it is asked after the container was built (once per compiled container, whichever process asks first), it writes one warning line
 * for each plugin that could not be loaded, with the reason: the container is built before the site's logger exists.
 */
final class LegacyPluginGate implements PluginGate
{
    private bool $warned = false;

    /**
     * Takes the kernel, the list of plugins that failed to load, the logger and the kernel's cache folder.
     *
     * @param \Closure(): LoggerInterface $logger Fetched when the warning is written, because the site's logger exists only once the legacy application has booted
     */
    public function __construct(
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        private readonly BrokenPlugins $brokenPlugins,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
        #[Autowire(param: 'kernel.cache_dir')]
        private readonly string $cacheDir,
    )
    {
    }

    /**
     * Whether the plugin is on, by the rules above. Never throws, and answers false before the legacy application has loaded its plugins.
     */
    public function isEnabled(string $plugin): bool
    {
        if (!$this->kernel->legacyBooted() && !$this->kernel->legacyBooting()) {
            return false;
        }
        // While the legacy application boots, the list of loaded plugins is known once Plugins::init() has built them (just before
        // `plugins/loaded`); before that the answer is no.
        $plugins = Idno::site()?->plugins();
        if ($plugins === null) {
            return false;
        }
        $this->warnOnce();
        if ($this->brokenPlugins->has($plugin)) {
            return false;
        }

        return $plugins->get($plugin) !== false;
    }

    /**
     * Logs the broken plugins once per compiled container: the first process to create the marker in the container's cache directory writes them.
     */
    private function warnOnce(): void
    {
        if ($this->warned) {
            return;
        }
        $broken = $this->brokenPlugins->all();
        if ($broken === []) {
            return;
        }
        $this->warned = true;
        $marker = @fopen($this->cacheDir . '/broken-plugins-logged', 'x');
        if ($marker === false) {
            return;
        }
        fclose($marker);
        foreach ($broken as $name => $reason) {
            ($this->logger)()->warning(sprintf('The plugin %s could not be loaded and is left out: %s', $name, $reason));
        }
    }
}
