<?php

declare(strict_types=1);

namespace Idno\Kernel;

use Idno\Kernel\Compiler\PluginIsolationPass;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

/**
 * The installed plugins that were left out of the container because their code did not load or their services could not be wired, each with
 * the reason, written for the site's administrator (the container parameter `idno.broken_plugins`).
 *
 * The parameter is read from the compiled container when it is asked for, not given to services as `%idno.broken_plugins%`: that placeholder is
 * resolved before `PluginIsolationPass` adds the plugins whose services could not be wired.
 */
final class BrokenPlugins
{
    /** @var array<string, string>|null */
    private ?array $all = null;

    /**
     * @param ContainerBagInterface $parameters the compiled container's parameters, read when a plugin is asked about
     */
    public function __construct(private readonly ContainerBagInterface $parameters)
    {
    }

    /**
     * @return array<string, string> plugin name => reason
     */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $broken = $this->parameters->has(PluginIsolationPass::PARAMETER) ? $this->parameters->get(PluginIsolationPass::PARAMETER) : [];
        $all = [];
        foreach (is_array($broken) ? $broken : [] as $name => $reason) {
            $all[(string) $name] = (string) $reason;
        }

        return $this->all = $all;
    }

    /**
     * Whether the plugin was left out of the container: `if ($broken->has('Photo')) { ... }`. Asking about a plugin
     * that is not installed gives false.
     */
    public function has(string $plugin): bool
    {
        return isset($this->all()[$plugin]);
    }
}
