<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\Compiler\PluginDecoratorsPass;
use Idno\Kernel\Compiler\PluginIsolationPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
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

    /** Catches: a broken plugin that decorates a core service (`#[AsDecorator]`) failing the build of the whole site, or taking that service's tags with it. */
    public function testABrokenPluginDecoratingACoreServiceLeavesThatServiceAsItWas(): void
    {
        $container = $this->container();
        $this->coreMailer($container);
        $this->decorator($container, 'Foo', \ArrayObject::class, 0)->addError('Cannot autowire service "IdnoPlugins\\Foo\\Mailer".');

        $container->compile();

        $this->assertSame(['Foo'], array_keys($container->getParameter(PluginIsolationPass::PARAMETER)));
        $this->assertInstanceOf(\stdClass::class, $container->get('core.mailer'));
        $this->assertInstanceOf(\ArrayObject::class, $container->get('core.user'));
        $this->assertSame([['event' => 'sent']], $container->findDefinition('core.mailer')->getTag('core.listener'));
    }

    /**
     * @return iterable<string, array{list<string>, class-string}>
     */
    public static function brokenDecorators(): iterable
    {
        yield 'the outer one' => [['Bar'], \ArrayObject::class];
        yield 'the inner one' => [['Foo'], \ArrayIterator::class];
        yield 'both' => [['Bar', 'Foo'], \stdClass::class];
    }

    /**
     * Catches: two plugins decorating the same core service, one or both broken, failing the build or leaving the service without its tags
     * (or with the broken plugin's).
     *
     * @param list<string>  $broken
     * @param class-string $expected
     *
     * @dataProvider brokenDecorators
     */
    public function testABrokenPluginInAChainOfDecoratorsLeavesTheRestOfTheChain(array $broken, string $expected): void
    {
        $container = $this->container();
        $this->coreMailer($container);
        // The higher priority is applied first: Foo wraps the core service, Bar wraps Foo.
        foreach (['Foo' => [\ArrayObject::class, 10], 'Bar' => [\ArrayIterator::class, 0]] as $plugin => [$class, $priority]) {
            $decorator = $this->decorator($container, $plugin, $class, $priority);
            if (in_array($plugin, $broken, true)) {
                $decorator->addError(sprintf('Cannot autowire service "IdnoPlugins\\%s\\Mailer".', $plugin));
            }
        }

        $container->compile();

        $this->assertSame($broken, array_keys($container->getParameter(PluginIsolationPass::PARAMETER)));
        $this->assertInstanceOf($expected, $container->get('core.mailer'));
        $this->assertSame([['event' => 'sent']], $container->findDefinition('core.mailer')->getTag('core.listener'));
        $this->assertCount(1, $container->findTaggedServiceIds('core.listener'));
        foreach (['Foo', 'Bar'] as $plugin) {
            $this->assertCount(in_array($plugin, $broken, true) ? 0 : 1, $container->findTaggedServiceIds(strtolower($plugin) . '.listener'), $plugin);
        }
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(PluginIsolationPass::PARAMETER, []);
        $container->addCompilerPass(new PluginDecoratorsPass(), PassConfig::TYPE_OPTIMIZE, 100);
        $container->addCompilerPass(new PluginIsolationPass(), PassConfig::TYPE_BEFORE_REMOVING, 100);

        return $container;
    }

    /** A core service with a tag of its own, and another core service that takes it. */
    private function coreMailer(ContainerBuilder $container): void
    {
        $container->register('core.mailer', \stdClass::class)->setPublic(true)->addTag('core.listener', ['event' => 'sent']);
        $container->register('core.user', \ArrayObject::class)->setPublic(true)->addArgument(new Reference('core.mailer'));
    }

    /** A plugin service that decorates core.mailer, with a tag of its own. */
    private function decorator(ContainerBuilder $container, string $plugin, string $class, int $priority): Definition
    {
        return $container->register(sprintf('IdnoPlugins\\%s\\Mailer', $plugin), $class)
            ->setDecoratedService('core.mailer', null, $priority)
            ->addArgument(new Reference('.inner'))
            ->addTag(PluginIsolationPass::TAG, ['name' => $plugin])
            ->addTag(strtolower($plugin) . '.listener', ['event' => 'sent']);
    }
}
