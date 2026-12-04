<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\Compiler\PluginIsolationPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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
}
