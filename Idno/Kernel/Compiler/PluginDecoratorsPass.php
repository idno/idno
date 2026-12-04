<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Prepares, before Symfony applies decorations, for PluginIsolationPass to undo the decoration of a plugin it leaves out.
 *
 * Applying a decoration moves the decorated service's tags onto its decorator. `idno.plugin` is made one of the tags Symfony leaves
 * where they are (`container.behavior_describing_tags`, which Symfony's own passes have consumed by now), so that it stays on the
 * service of the plugin it names: a core decorator wrapped around a plugin's never counts as the plugin's, and a plugin's service that
 * another plugin decorates is still its own. The tags each decorator (a plugin's or the site's own) has before the move are noted in the
 * parameter `idno.plugin_decorators` (service id => tag names). PluginIsolationPass removes both parameters. Registered by
 * Idno\Kernel::build() as an optimisation pass that runs before Symfony's; not a service.
 */
final class PluginDecoratorsPass implements CompilerPassInterface
{
    public const PARAMETER = 'idno.plugin_decorators';

    public const KEPT_TAGS = 'container.behavior_describing_tags';

    /** What DecoratorServicePass keeps on a decorated service when the parameter is not set. */
    private const SYMFONY_KEPT_TAGS = ['proxy', 'container.do_not_inline', 'container.service_locator', 'container.service_subscriber', 'container.service_subscriber.locator'];

    public function process(ContainerBuilder $container): void
    {
        $kept = $container->hasParameter(self::KEPT_TAGS) ? (array) $container->getParameter(self::KEPT_TAGS) : self::SYMFONY_KEPT_TAGS;
        $container->setParameter(self::KEPT_TAGS, array_values(array_unique([...$kept, PluginIsolationPass::TAG])));

        $decorators = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if ($definition->getDecoratedService() !== null) {
                $decorators[$id] = array_keys($definition->getTags());
            }
        }
        $container->setParameter(self::PARAMETER, $decorators);
    }
}
