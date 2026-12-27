<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\Compiler\PluginIsolationPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Which plugins the container leaves out once their services have been autowired.
 */
final class PluginIsolationPassTest extends TestCase
{
    /** Catches: a healthy plugin switched off because its Service/ folder holds a value object that nothing uses and the container cannot autowire. */
    public function testAnUnusableValueObjectDoesNotMarkItsPluginBroken(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(PluginIsolationPass::PARAMETER, []);
        $container->register('IdnoPlugins\\Fine\\Service\\Result')
            ->addTag(PluginIsolationPass::TAG, ['name' => 'Fine'])
            ->addError('Cannot autowire service "IdnoPlugins\\Fine\\Service\\Result": argument "$text" of method "__construct()" is type-hinted "string".');
        $container->register('IdnoPlugins\\Fine\\Service\\Greeter')
            ->addTag(PluginIsolationPass::TAG, ['name' => 'Fine'])
            ->setPublic(true);

        (new PluginIsolationPass())->process($container);

        $this->assertSame([], $container->getParameter(PluginIsolationPass::PARAMETER));
        $this->assertTrue($container->hasDefinition('IdnoPlugins\\Fine\\Service\\Greeter'));
    }

    /** Catches: a broken plugin's database middleware switching off the site's other middlewares, which are passed in the same method call. */
    public function testABrokenPluginLeavesTheOtherEntriesOfAMethodCall(): void
    {
        $container = $this->container();
        $container->register('core.part', \stdClass::class);
        $container->register('core.parts', \ArrayObject::class)
            ->setPublic(true)
            ->addMethodCall('exchangeArray', [[new Reference('core.part'), new Reference('IdnoPlugins\\Foo\\Part')]]);
        $container->register('IdnoPlugins\\Foo\\Part', \stdClass::class)
            ->addTag(PluginIsolationPass::TAG, ['name' => 'Foo'])
            ->addError('Cannot autowire service "IdnoPlugins\\Foo\\Part".');

        $container->compile();

        $this->assertSame(['Foo'], array_keys($container->getParameter(PluginIsolationPass::PARAMETER)));
        $this->assertCount(1, $container->get('core.parts'));
    }

    /** A container with an empty list of plugin classes and the plugin isolation pass added, ready for the test to add services to. */
    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(PluginIsolationPass::PARAMETER, []);
        $container->addCompilerPass(new PluginIsolationPass(), PassConfig::TYPE_BEFORE_REMOVING, 100);

        return $container;
    }
}
