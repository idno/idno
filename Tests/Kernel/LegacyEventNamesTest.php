<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * The legacy events are dispatched on the kernel's own dispatcher, so a legacy event name that is also the name of an event a Symfony
 * component dispatches would make the two one event: legacy listeners would run on the kernel's request, and container listeners of the
 * kernel on a legacy event. A guard over the names the code triggers and listens to.
 */
final class LegacyEventNamesTest extends TestCase
{
    /**
     * The names a Symfony component this site uses dispatches events under: the constants of its event classes, and the event classes
     * Messenger and Security dispatch by class name.
     *
     * @return array<string, string> name => where it comes from
     */
    private static function symfonyEventNames(): array
    {
        $names = [];
        $constants = [
            \Symfony\Component\HttpKernel\KernelEvents::class,
            \Symfony\Component\Console\ConsoleEvents::class,
            \Symfony\Component\Security\Http\SecurityEvents::class,
            \Symfony\Component\Security\Core\AuthenticationEvents::class,
            'Symfony\Component\Form\FormEvents',
        ];
        foreach ($constants as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getConstants() as $constant => $value) {
                if (is_string($value)) {
                    $names[$value] = $class . '::' . $constant;
                }
            }
        }
        $vendor = dirname(__DIR__, 2) . '/vendor/symfony';
        foreach (['messenger/Event' => 'Symfony\Component\Messenger\Event', 'security-http/Event' => 'Symfony\Component\Security\Http\Event'] as $directory => $namespace) {
            foreach (glob($vendor . '/' . $directory . '/*.php') ?: [] as $file) {
                $names[$namespace . '\\' . basename($file, '.php')] = 'the event class';
            }
        }

        return $names;
    }

    /**
     * The string literals given as the first argument of `->triggerEvent(` or `->addListener(` in the PHP files of Idno/ and IdnoPlugins/.
     *
     * @return array<string, string> name => the first file and line it is in
     */
    private static function legacyEventNames(): array
    {
        $root = dirname(__DIR__, 2);
        $names = [];
        foreach (['Idno', 'IdnoPlugins'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $file->getPathname();
                if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/') || str_contains($path, '/external/')) {
                    continue;
                }
                $tokens = array_values(array_filter(
                    token_get_all((string) file_get_contents($path)),
                    static fn (mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
                ));
                foreach ($tokens as $i => $token) {
                    if (!is_array($token) || $token[0] !== T_STRING || !in_array(strtolower($token[1]), ['triggerevent', 'addlistener'], true)) {
                        continue;
                    }
                    $before = $tokens[$i - 1] ?? null;
                    $argument = $tokens[$i + 2] ?? null;
                    if (!is_array($before) || !in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                        || ($tokens[$i + 1] ?? null) !== '(' || !is_array($argument) || $argument[0] !== T_CONSTANT_ENCAPSED_STRING) {
                        continue;
                    }
                    $name = stripcslashes(substr($argument[1], 1, -1));
                    $names[$name] ??= substr($path, strlen($root) + 1) . ':' . $argument[2];
                }
            }
        }

        return $names;
    }

    /** Catches: a legacy listener on a name a Symfony component dispatches, which on the one shared dispatcher would make them one event. */
    public function testNoLegacyEventNameIsAKernelEventName(): void
    {
        $legacy = self::legacyEventNames();
        $this->assertNotSame([], $legacy, 'the scan finds the legacy event names');

        $clashes = [];
        foreach (array_intersect_key($legacy, self::symfonyEventNames()) as $name => $where) {
            $clashes[] = $name . ' (' . $where . ')';
        }

        $this->assertSame([], $clashes, 'legacy event names that Symfony dispatches too');
    }
}
