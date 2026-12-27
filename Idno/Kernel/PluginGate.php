<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * Whether a plugin is on: the one answer for a plugin's routes, its listeners, its commands and its webmention targets.
 *
 * A plugin is on when the site has loaded it (enabled by the administrator or kept on by the server's configuration) and its code loaded
 * (it is not in the container parameter `idno.broken_plugins`). No plugin is on while the site's own application is not running: the
 * installer, the upgrade and a site whose database needs upgrading.
 */
interface PluginGate
{
    /**
     * Whether a plugin is on.
     *
     * @param string $plugin the plugin's name, as its folder and namespace have it (`IdnoPlugins\<name>\`)
     */
    public function isEnabled(string $plugin): bool;
}
