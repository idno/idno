<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * The legacy events are dispatched on the kernel's own dispatcher, so a legacy event name that is also the name of an event a Symfony
 * component dispatches would make the two one event: legacy listeners would run on the kernel's request, and container listeners of the
 * kernel on a legacy event. A guard over the names the code triggers and listens to. It reads the working copy as it is on disk, so a plugin
 * or theme dropped into the checkout that git does not track is read too.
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
        $vendor = dirname(__DIR__, 3) . '/vendor/symfony';
        $byClass = [
            'messenger/Event' => 'Symfony\Component\Messenger\Event',
            'security-http/Event' => 'Symfony\Component\Security\Http\Event',
            'mailer/Event' => 'Symfony\Component\Mailer\Event',
        ];
        foreach ($byClass as $directory => $namespace) {
            foreach (glob($vendor . '/' . $directory . '/*.php') ?: [] as $file) {
                $names[$namespace . '\\' . basename($file, '.php')] = 'the event class';
            }
        }

        return $names;
    }

    /**
     * The names given as the first argument of `->triggerEvent(` or `->addListener(` in the PHP files of Idno/, IdnoPlugins/, ConsolePlugins/,
     * Themes/ and templates/: a string literal, or a class constant (`Foo::BAR`, `self::BAR`), whose value is read.
     *
     * @return array<string, string> name => the first file and line it is in
     */
    private static function legacyEventNames(): array
    {
        $root = dirname(__DIR__, 3);
        $names = [];
        foreach (['Idno', 'IdnoPlugins', 'ConsolePlugins', 'Themes', 'templates'] as $directory) {
            if (!is_dir($root . '/' . $directory)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $file->getPathname();
                if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/') || str_contains($path, '/external/')) {
                    continue;
                }
                $where = substr($path, strlen($root) + 1);
                foreach (self::eventNamesIn((string) file_get_contents($path), $where) as $name => $line) {
                    $names[$name] ??= $where . ':' . $line;
                }
            }
        }

        return $names;
    }

    /**
     * Finds the event names a PHP file triggers or listens for.
     *
     * @param string $code the PHP source to read
     * @param string $where the file the code is from, used in the messages about names that cannot be read
     * @return array<string, int> name => line
     */
    private static function eventNamesIn(string $code, string $where): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn (mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $namespace = '';
        $imports = [];
        $class = null;
        $names = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE && is_array($tokens[$i + 1] ?? null) && in_array($tokens[$i + 1][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $tokens[$i + 1][1];
                $imports = [];
                $class = null;
                continue;
            }
            // An import (`use A\B;`, `use A\B as C;`), not a closure's `use (` or a trait's `use` inside a class.
            if ($token[0] === T_USE && $class === null && is_array($tokens[$i + 1] ?? null) && in_array($tokens[$i + 1][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $imported = ltrim($tokens[$i + 1][1], '\\');
                $alias = ($tokens[$i + 2][0] ?? null) === T_AS ? $tokens[$i + 3][1] : substr((string) strrchr('\\' . $imported, '\\'), 1);
                $imports[strtolower($alias)] = $imported;
                continue;
            }
            if ($token[0] === T_CLASS && ($tokens[$i - 1][0] ?? null) !== T_DOUBLE_COLON && ($tokens[$i - 1][0] ?? null) !== T_NEW && is_array($tokens[$i + 1] ?? null)) {
                $class = ltrim($namespace . '\\' . $tokens[$i + 1][1], '\\');
                continue;
            }
            if ($token[0] !== T_STRING || !in_array(strtolower($token[1]), ['triggerevent', 'addlistener'], true)) {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            if (!is_array($before) || !in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $argument = $tokens[$i + 2] ?? null;
            if (is_array($argument) && $argument[0] === T_CONSTANT_ENCAPSED_STRING && in_array($tokens[$i + 3] ?? null, [',', ')'], true)) {
                $names[stripcslashes(substr($argument[1], 1, -1))] ??= $argument[2];
                continue;
            }
            $constant = $tokens[$i + 4] ?? null;
            if (!is_array($argument) || !in_array($argument[0], [T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                || !is_array($tokens[$i + 3] ?? null) || $tokens[$i + 3][0] !== T_DOUBLE_COLON
                || !is_array($constant) || $constant[0] !== T_STRING || !in_array($tokens[$i + 5] ?? null, [',', ')'], true)) {
                continue;
            }
            $owner = self::className($argument, $namespace, $imports, $class);
            $value = $owner !== null && defined($owner . '::' . $constant[1]) ? constant($owner . '::' . $constant[1]) : null;
            if (!is_string($value)) {
                throw new \RuntimeException(sprintf('%s:%d: the event name %s::%s cannot be read.', $where, $argument[2], $argument[1], $constant[1]));
            }
            $names[$value] ??= $argument[2];
        }

        return $names;
    }

    /**
     * The class a name in code stands for, from the file's namespace and imports.
     *
     * @param array{int, string, int} $name the name token: its type, its text and its line
     * @param array<string, string> $imports lower-case alias => class
     */
    private static function className(array $name, string $namespace, array $imports, ?string $class): ?string
    {
        if ($name[0] === T_NAME_FULLY_QUALIFIED) {
            return ltrim($name[1], '\\');
        }
        if (in_array(strtolower($name[1]), ['self', 'static'], true)) {
            return $class;
        }
        $first = strtolower(explode('\\', $name[1])[0]);
        if (isset($imports[$first])) {
            return $imports[$first] . substr($name[1], strlen($first));
        }

        return ltrim($namespace . '\\' . $name[1], '\\');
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
