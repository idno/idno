<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * A plugin whose code is on disk (installed, whether or not the site has it enabled).
 */
final class InstalledPlugin
{
    /**
     * @param string $name      the plugin's name, the second part of its namespace (`IdnoPlugins\<name>\`)
     * @param string $directory the absolute real path of the plugin's folder (the one holding `Main.php`)
     * @param string $origin    where it was found: `checkout`, `external` (the server's `external_plugin_path`),
     *                          `direct` (the server's `directloadplugins`) or `console` (`ConsolePlugins/`)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $directory,
        public readonly string $origin,
    )
    {
    }
}
