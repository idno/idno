<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\PageHandler;
use Idno\Http\ControllerAddresses;
use Idno\Http\Controller\FallbackController;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SitePage;
use Idno\Kernel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Serves a request with a controller action that is routed by the route table (`#[RoutedByLegacyTable]`), for the addresses the site decides at run time:
 * content types and plugins register their own permalink patterns at boot, so no compiled `#[Route]` can say them.
 *
 * It acts on a request no route took (Symfony matched the fallback route, `FallbackController::ROUTE`) and asks the table what it holds for it
 * (`PageHandler::choiceFor()`: the class, the arguments, the `.md` rule; an exact key first and then the patterns in order). When the class names an action
 * (the public constant `ACTION`, which it declares itself: a placeholder, never a subclass of one), the action carries `#[RoutedByLegacyTable]` and its
 * `#[SitePage]` takes the request's method, the request is routed to it: `_controller`, `_route`, the route's parameters (`argument0`, `argument1`, ...: the
 * pattern's captured groups, in order) and the Markdown flag of the `.md` rule. Any other request is left to the fallback, the site's 404 page, and so are
 * the methods the action does not take (the real method and the one an override header names) and an address a controller takes in another method
 * (`ControllerAddresses`: a POST of the profile form's address is not the profile's friendly content path).
 *
 * It does nothing, and builds nothing, when this kernel did not boot the legacy application, and for a request that is not the fallback's: the table is a
 * service closure, fetched only for a request it acts on.
 */
final class LegacyRoutedPages
{
    /** @var array<string, ?array{0: class-string, 1: string}> the action each class names itself, by class */
    private static array $actions = [];

    /** @var array<string, ?RoutedByLegacyTable> the attribute of each action, by `Class::method` */
    private static array $routedBy = [];

    /**
     * Builds the listener with the kernel, the route table (fetched only for a request it acts on) and the check for addresses controllers take.
     *
     * @param \Closure(): PageHandler $routes Gives the legacy route table when called
     */
    public function __construct(
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        #[AutowireServiceClosure(PageHandler::class)]
        private readonly \Closure $routes,
        private readonly ControllerAddresses $controllers,
    )
    {
    }

    /**
     * Routes a request no route took to the controller action that the route table holds for it, when the class names one. Runs after RouterListener (32)
     * and PluginRouteGate (31), which may hand a request to the fallback, and before the firewall (8).
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 29)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->kernel->legacyBooted()) {
            return;
        }
        $request = $event->getRequest();
        if ($request->attributes->get('_route') !== FallbackController::ROUTE) {
            return;
        }

        $choice = PageHandler::choiceFor(($this->routes)(), $request);
        if ($choice === []) {
            return;
        }
        $action = self::actionOf($choice['class']);
        if ($action === null) {
            return;
        }
        $routed = self::routedBy($action);
        $page = SitePage::of($action);
        if ($routed === null || $page === null || !$page->allows($request->getMethod()) || !$page->allows($request->getRealMethod())) {
            return;
        }
        // an address a controller takes in another method is that page's, and this method one it does not take: the site's 404 page
        if ($this->controllers->takenByAController($request)) {
            return;
        }

        $parameters = [];
        foreach ($choice['arguments'] as $position => $value) {
            $parameters['argument' . $position] = $value;
        }
        $request->attributes->remove('path');
        $request->attributes->add($parameters + [
            '_controller' => $action[0] . '::' . $action[1],
            '_route' => $routed->route,
            '_route_params' => $parameters,
            '_idno_legacy_routed' => true,
            '_idno_markdown_suffix' => $choice['markdown'],
        ]);
    }

    /**
     * The action a class names in its own `ACTION`: the class declares the constant itself (a subclass inherits it and is no page of that action) and the
     * constant is not null. Null for anything else.
     *
     * @param  string $class The name of the placeholder class
     * @return array{0: class-string, 1: string}|null The controller class and method the class names; null when it names none
     */
    public static function actionOf(string $class): ?array
    {
        if (array_key_exists($class, self::$actions)) {
            return self::$actions[$class];
        }
        $action = null;
        if (class_exists($class) && defined($class . '::ACTION')) {
            $reflection = new \ReflectionClass($class);
            $constant = $reflection->getReflectionConstant('ACTION');
            $value = $constant !== false && $constant->getDeclaringClass()->getName() === $reflection->getName() ? $constant->getValue() : null;
            if (is_array($value) && count($value) === 2 && is_string($value[0]) && is_string($value[1])) {
                $action = [$value[0], $value[1]];
            }
        }

        return self::$actions[$class] = $action;
    }

    /**
     * The `#[RoutedByLegacyTable]` of an action, null when the method has none (or does not exist).
     *
     * @param array{0: class-string, 1: string} $action The controller class and method
     */
    public static function routedBy(array $action): ?RoutedByLegacyTable
    {
        $key = $action[0] . '::' . $action[1];
        if (array_key_exists($key, self::$routedBy)) {
            return self::$routedBy[$key];
        }
        $routed = null;
        if (class_exists($action[0]) && method_exists($action[0], $action[1])) {
            foreach ((new \ReflectionMethod($action[0], $action[1]))->getAttributes(RoutedByLegacyTable::class) as $attribute) {
                $routed = $attribute->newInstance();
                break;
            }
        }

        return self::$routedBy[$key] = $routed;
    }
}
