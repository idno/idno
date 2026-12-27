<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\Compiler\PluginContributionsPass;
use Idno\Kernel\Compiler\PluginIsolationPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** A plugin's webmention receiver, registered under the name of a page of core (the home page). */
#[AsTaggedItem(index: 'Idno\Pages\Homepage')]
final class WebmentionReceiverOfACorePage
{
}

/** A plugin's webmention receiver, registered under the name of a page of its own. */
#[AsTaggedItem(index: 'IdnoPlugins\Fixture\Pages\View')]
final class WebmentionReceiverOfItsOwnPage
{
}

/**
 * Which plugins are left out because of what their services register.
 */
final class PluginContributionsPassTest extends TestCase
{
    /** Catches: a plugin that is switched off taking the webmentions of the site's home page, by registering its receiver under that page's name. */
    public function testAPluginCannotReceiveWebmentionsForACorePage(): void
    {
        $container = $this->container(WebmentionReceiverOfACorePage::class);

        (new PluginContributionsPass())->process($container);

        $this->assertSame(['Fixture'], array_keys($container->getParameter(PluginIsolationPass::PARAMETER)));
    }

    /** Catches: a plugin that takes the webmentions of its own pages being left out as if it had taken a core page's. */
    public function testAPluginCanReceiveWebmentionsForItsOwnPage(): void
    {
        $container = $this->container(WebmentionReceiverOfItsOwnPage::class);

        (new PluginContributionsPass())->process($container);

        $this->assertSame([], $container->getParameter(PluginIsolationPass::PARAMETER));
    }

    /** A container with one plugin's service, tagged as a webmention receiver, of the given class. */
    private function container(string $class): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(PluginIsolationPass::PARAMETER, []);
        $container->register($class, $class)
            ->addTag(PluginIsolationPass::TAG, ['name' => 'Fixture'])
            ->addTag('idno.webmention_receiver');

        return $container;
    }
}
