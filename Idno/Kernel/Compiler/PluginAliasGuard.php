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
 * Symfony sets such an alias at the end of a load, and sets it again at the end of every later load (the loader keeps it), and setting it
 * drops the definition of the same id, so a pass could not put the definition back: config/services.php calls begin() before each load of a
 * folder and refuse() right after it.
 */
final class PluginAliasGuard
{
    /**
     * What the container holds before a folder is loaded.
     *
     * @return array{definitions: array<string, Definition>, aliases: array<string, Alias>} the container's definitions and aliases by id, for `refuse()` to compare with
     */
    public static function begin(ContainerBuilder $container): array
    {
        return ['definitions' => $container->getDefinitions(), 'aliases' => $container->getAliases()];
    }

    /**
     * Undoes every alias to a plugin's service whose id is not in that plugin's namespace, putting back what it replaced (a core service, or
     * another plugin's), and says which plugins that makes unusable. Called after each load: the aliases of an earlier load come back with it.
     *
     * @param array{definitions: array<string, Definition>, aliases: array<string, Alias>} $before what `begin()` returned before the folder was loaded
     *
     * @return array<string, string> plugin name => why
     */
    public static function refuse(ContainerBuilder $container, array $before): array
    {
        $refused = [];
        foreach ($container->getAliases() as $id => $alias) {
            // (an alias for an argument name that is not a plain word is also registered as '.<type> $name': it is the plugin's when the type is)
            if (preg_match('/^IdnoPlugins\\\\([^\\\\]+)\\\\/', (string) $alias, $owner) !== 1 || str_starts_with(ltrim($id, '.'), $owner[0])) {
                continue;
            }
            $container->removeAlias($id);
            if (isset($before['aliases'][$id])) {
                $container->setAlias($id, $before['aliases'][$id]);
            } elseif (isset($before['definitions'][$id]) && !$container->hasDefinition($id)) {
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
