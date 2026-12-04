<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Notes, before Symfony applies decorations, which plugin each decorating service (`#[AsDecorator]`) belongs to and which tags are
 * its own. Applying a decoration moves the decorated service's tags onto its decorator, and, when two decorate the same service, the
 * inner one's tags (`idno.plugin` with them) onto the outer one: PluginIsolationPass reads the note to undo the decoration of a plugin
 * it leaves out. The note is the parameter `idno.plugin_decorators` (service id => plugin name and tag names), which
 * PluginIsolationPass removes. Registered by Idno\Kernel::build() as an optimisation pass that runs before Symfony's; not a service.
 */
final class PluginDecoratorsPass implements CompilerPassInterface
{
    public const PARAMETER = 'idno.plugin_decorators';

    public function process(ContainerBuilder $container): void
    {
        $decorators = [];
        foreach ($container->findTaggedServiceIds(PluginIsolationPass::TAG) as $id => $tags) {
            $definition = $container->getDefinition($id);
            if ($definition->getDecoratedService() !== null) {
                $decorators[$id] = ['plugin' => (string) ($tags[0]['name'] ?? ''), 'tags' => array_keys($definition->getTags())];
            }
        }
        $container->setParameter(self::PARAMETER, $decorators);
    }
}
