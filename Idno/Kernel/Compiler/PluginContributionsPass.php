<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Leaves out a plugin whose services would change the site whether or not the plugin is enabled.
 *
 * Only a plugin's routes, listeners, commands and webmention receivers ask whether it is on (PluginRouteGate, PluginListener,
 * PluginCommandLoader, PluginGate). Anything else Symfony collects from a plugin's service (a decorator of a core service, a value
 * resolver, a security voter, a Messenger handler, a cache warmer, a Monolog processor, ...) would be used on every request, in the
 * installer and in the upgrade, while the plugin is off. So a plugin with a service that decorates another (`#[AsDecorator]`, or a
 * `container.decorator` tag) or carries a tag not in ALLOWED_TAGS is named in the parameter `idno.broken_plugins` with a reason that
 * names the tag or the decorated service; its decorations are not applied and the refused tags are taken off its services, so nothing
 * collects them. PluginIsolationPass then removes its services as it removes any broken plugin's.
 *
 * A webmention receiver is registered under the name of a page; a plugin's may only be under a page of its own (`IdnoPlugins\<Name>\`),
 * since the site's pages ask for theirs by name whether or not the plugin is on.
 *
 * Twig extensions are allowed: a plugin's Twig function exists whether or not the plugin is on, and does nothing until a template calls it.
 *
 * Runs after Symfony's autoconfiguration and `#[AsDecorator]` (TYPE_BEFORE_OPTIMIZATION, priority 100) and before every pass that collects
 * tagged services (priority 32 and lower). Registered by Idno\Kernel::build(); not a service.
 */
final class PluginContributionsPass implements CompilerPassInterface
{
    /**
     * The tags a plugin's service may carry. The first group is asked through the plugin's on-switch; the rest do nothing by themselves.
     */
    public const ALLOWED_TAGS = [
        // asked through the gate: routes (PluginRouteLoader, PluginRouteGate), listeners (PluginListenerPass), commands
        // (PluginCommandPass), webmention receivers (asked only for a plugin route whose plugin is on)
        'routing.controller',
        'controller.service_arguments',
        'kernel.event_listener',
        'kernel.event_subscriber',
        'console.command',
        'console.command.service_arguments',
        'idno.webmention_receiver',
        // inert until something the plugin owns uses them
        PluginIsolationPass::TAG,
        'twig.extension',
        'twig.attribute_extension',
        'twig.runtime',
        'kernel.reset',
        'container.excluded',
        'container.service_subscriber',
        'container.service_locator',
        'container.reversible',
        'container.no_preload',
        'container.preload',
    ];

    /**
     * Adds to `idno.broken_plugins` each plugin that has a service this pass refuses, and strips that plugin's
     * decorations and unlisted tags so nothing collects them.
     */
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, string> $broken */
        $broken = $container->hasParameter(PluginIsolationPass::PARAMETER) ? (array) $container->getParameter(PluginIsolationPass::PARAMETER) : [];

        /** @var array<string, list<string>> $services plugin name => its service ids */
        $services = [];
        foreach ($container->findTaggedServiceIds(PluginIsolationPass::TAG) as $id => $tags) {
            $services[(string) ($tags[0]['name'] ?? '')][] = $id;
        }

        foreach ($services as $plugin => $ids) {
            $reason = null;
            foreach ($ids as $id) {
                $reason ??= $this->refusal($id, $container);
            }
            if ($reason === null) {
                continue;
            }
            $broken[$plugin] ??= str_replace('%', '%%', PluginIsolationPass::boundedReason($reason));
            foreach ($ids as $id) {
                $definition = $container->getDefinition($id);
                $definition->setDecoratedService(null);
                foreach (array_keys($definition->getTags()) as $tag) {
                    if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                        $definition->clearTag($tag);
                    }
                }
            }
        }

        ksort($broken);
        $container->setParameter(PluginIsolationPass::PARAMETER, $broken);
    }

    /**
     * Why the service cannot be a plugin's, or null.
     */
    private function refusal(string $id, ContainerBuilder $container): ?string
    {
        $definition = $container->getDefinition($id);
        $plugin = (string) ($definition->getTag(PluginIsolationPass::TAG)[0]['name'] ?? '');
        $decorated = $definition->getDecoratedService();
        if ($decorated !== null) {
            return sprintf(
                'It changes the site\'s service %s (%s decorates it), which a plugin cannot do: the change would stay while the plugin is off. Remove the plugin, or ask its author for a version without this.',
                $decorated[0],
                $id
            );
        }
        foreach (array_keys($definition->getTags()) as $tag) {
            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                return sprintf(
                    'It registers a "%s" service (%s), which a plugin cannot do: Idno would use it while the plugin is off. Remove the plugin, or ask its author for a version without this.',
                    $tag,
                    $id
                );
            }
        }
        foreach ($this->receiverIndexes($definition) as $index) {
            if (!str_starts_with($index, 'IdnoPlugins\\' . $plugin . '\\')) {
                return sprintf(
                    'It receives webmentions for the page "%s" (%s), which is not one of its own: a plugin cannot take the webmentions of the site\'s pages. Remove the plugin, or ask its author for a version without this.',
                    $index,
                    $id
                );
            }
        }

        return null;
    }

    /**
     * The page names a webmention receiver is registered under: in its tag, and in the `#[AsTaggedItem]` of its class.
     *
     * @return list<string> The page names the receiver is tagged or attributed with; empty when the service is not a webmention receiver
     */
    private function receiverIndexes(Definition $definition): array
    {
        if (!$definition->hasTag('idno.webmention_receiver')) {
            return [];
        }
        $indexes = [];
        foreach ($definition->getTag('idno.webmention_receiver') as $attributes) {
            foreach (['index', 'key'] as $name) {
                if (isset($attributes[$name])) {
                    $indexes[] = (string) $attributes[$name];
                }
            }
        }
        $class = $definition->getClass();
        if ($class !== null && class_exists($class)) {
            foreach ((new \ReflectionClass($class))->getAttributes(AsTaggedItem::class) as $attribute) {
                $index = $attribute->newInstance()->index;
                if ($index !== null) {
                    $indexes[] = $index;
                }
            }
        }

        return $indexes;
    }
}
