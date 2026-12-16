<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Keeps the aliases a plugin's classes ask for (`#[AsAlias]`, or an interface only one of its classes implements) to the plugin's own
 * names. An alias of any other id would replace the site's service of that id, or give a core service that asks for it a plugin's
 * object, for as long as the plugin is installed and whether or not it is on.
 *
 * Symfony sets such an alias while it loads the plugin's folders, and setting it drops the definition of the same id, so a pass could not
 * put the definition back: config/services.php calls begin() before the plugins load and refuse() after the last load.
 */
final class PluginAliasGuard
{
    /**
     * What the container holds before a plugin's folder is loaded.
     *
     * @return array{definitions: array<string, Definition>, aliases: array<string, Alias>}
     */
    public static function begin(ContainerBuilder $container): array
    {
        return ['definitions' => $container->getDefinitions(), 'aliases' => $container->getAliases()];
    }

    /**
     * Undoes every alias to a plugin's service whose id is not in that plugin's namespace, putting back what it replaced, and says which
     * plugins that makes unusable. Called once every folder has loaded: Symfony sets the aliases it has collected again with each load.
     *
     * @param array{definitions: array<string, Definition>, aliases: array<string, Alias>} $before
     *
     * @return array<string, string> plugin name => why
     */
    public static function refuse(ContainerBuilder $container, array $before): array
    {
        $refused = [];
        foreach ($container->getAliases() as $id => $alias) {
            if (preg_match('/^IdnoPlugins\\\\([^\\\\]+)\\\\/', (string) $alias, $owner) !== 1 || str_starts_with($id, $owner[0])) {
                continue;
            }
            $container->removeAlias($id);
            if (isset($before['aliases'][$id])) {
                $container->setAlias($id, $before['aliases'][$id]);
            } elseif (isset($before['definitions'][$id])) {
                $container->setDefinition($id, $before['definitions'][$id]);
            }
            $refused[$owner[1]] ??= sprintf(
                'It takes the place of the site\'s service %s (an alias to %s), which a plugin cannot do: the change would stay while the plugin is off. Remove the plugin, or ask its author for a version without this.',
                $id,
                (string) $alias
            );
        }

        return $refused;
    }
}
