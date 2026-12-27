<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\CascadeTwigLoader;
use Idno\Templating\IdnoTwigExtension;
use Idno\Templating\LocatedTemplate;
use Idno\Templating\PhpTemplateContext;
use Idno\Templating\TwigTemplateEngine;
use Idno\Templating\TemplateCascade;
use Idno\Templating\TemplateLocator;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;

/**
 * What drawing a template must not cost, counted and not timed (the timing test, PagePerformanceTest, is not run with the
 * suite): a path of the file system is looked at once and then remembered, the Twig loader resolves a name once, and a
 * template of the cascade is drawn without Twig building every function, filter, tag and operator of its extensions first.
 */
final class EngineCostTest extends TestCase
{
    private string $root;

    /** Makes an empty temporary directory for the files the tests write. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-engine-cost-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
    }

    /** Deletes the temporary directory and everything in it. */
    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() || $file->isLink() ? @rmdir($file->getPathname()) || @unlink($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** Writes a file under the temporary directory (making its folders) and returns its full path. */
    private function file(string $path, string $contents = 'x'): string
    {
        $path = $this->root . '/' . $path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }

    public function testAPathIsLookedAtOnceUntilADirectoryIsAddedOrTheFilesAreForgotten(): void
    {
        $present = $this->file('core/templates/default/a.tpl.php');
        $cascade = new TemplateCascade($this->root . '/core');

        $this->assertTrue($cascade->isFile($present));
        $this->assertFalse($cascade->isFile($this->root . '/core/templates/default/late.tpl.php'));
        unlink($present);
        $late = $this->file('core/templates/default/late.tpl.php');

        $this->assertTrue($cascade->isFile($present), 'a path that was a file is remembered as one');
        $this->assertFalse($cascade->isFile($late), 'a path that was not a file is remembered as none: no second system call');

        $cascade->forgetFiles();
        $this->assertFalse($cascade->isFile($present));
        $this->assertTrue($cascade->isFile($late));

        unlink($late);
        $this->file('plugin/templates/default/b.tpl.php');
        $cascade->addBase($this->root . '/plugin');
        $this->assertFalse($cascade->isFile($late), 'a new directory in the cascade starts the answers again');
    }

    public function testWhatIsRememberedIsBounded(): void
    {
        $cascade = new TemplateCascade($this->root);
        for ($i = 0; $i < TemplateCascade::REMEMBER_LIMIT + 10; ++$i) {
            $cascade->isFile($this->root . '/n' . $i);
        }

        $files = (new \ReflectionProperty($cascade, 'files'))->getValue($cascade);
        $this->assertLessThanOrEqual(TemplateCascade::REMEMBER_LIMIT, count($files));
    }

    public function testTheLoaderResolvesANameOnceAndTheLocatorsLookUpsAreNotRepeated(): void
    {
        $twig = $this->file('core/templates/default/shell/x.html.twig', 'x');
        $cascade = new TemplateCascade($this->root . '/core');
        $loader = new CascadeTwigLoader($cascade);
        $locator = new TemplateLocator($cascade);

        $this->assertSame($twig, $locator->locate('shell/x', 'default')?->path);
        unlink($twig);

        $this->assertTrue($loader->exists('default/shell/x.html.twig'), 'the file the locator found is the loader\'s: its path was not looked at again');
        $this->assertTrue($loader->isFresh('default/shell/x.html.twig', 0), 'and the answer needs no look at the file');
        $this->assertFalse($loader->exists('default/shell/gone.html.twig'));
        $this->file('core/templates/default/shell/gone.html.twig');
        $this->assertFalse($loader->exists('default/shell/gone.html.twig'), 'an answer is kept for the request, as the locator\'s is');

        $cascade->addBase($this->root);
        $this->expectException(LoaderError::class);
        $loader->getCacheKey('default/shell/x.html.twig');
    }

    public function testATemplateIsStatedAtMostOnceWhenFirstLoadedAndNeverAgainInTheSameProcess(): void
    {
        $source = $this->file('core/templates/default/shell/y.html.twig', 'plain');
        $cache = $this->root . '/compiled';
        $newEngine = function (TemplateCascade $cascade) use ($cache): TwigTemplateEngine {
            $twig = new Environment(new CascadeTwigLoader($cascade), ['cache' => new FilesystemCache($cache), 'auto_reload' => true]);

            return new TwigTemplateEngine(static fn (): Environment => $twig);
        };
        $context = new class () implements PhpTemplateContext {
            /** Returns the same context: the test draws no variables. */
            public function withVars(array $vars): static
            {
                return $this;
            }

            /** Does nothing. */
            public function forgetVariables(array $names): void
            {
            }

            /** Names the scope the template code runs in. */
            public function phpTemplateScope(): string
            {
                return self::class;
            }

            /**
             * Draws nothing: an empty string.
             *
             * @param string $templateName The template that would be drawn.
             * @param bool $returnBlank Whether a missing template gives a blank string; unused.
             *
             * @return string Always the empty string.
             */
            public function draw($templateName, $returnBlank = true)
            {
                return '';
            }

            /**
             * Draws nothing: an empty string.
             *
             * @param string $name The slot that would be drawn.
             *
             * @return string Always the empty string.
             */
            public function drawSlot($name)
            {
                return '';
            }
        };
        $located = new LocatedTemplate($source, 'twig', 'default', $this->root . '/core', 'default/shell/y.html.twig');
        $this->assertSame('plain', $newEngine(new TemplateCascade($this->root . '/core'))->render($located, [], $context), 'compiled once: the next engine finds the file');

        // A page's template was found by the locator before it is drawn: the cascade knows the path
        $cascade = new TemplateCascade($this->root . '/core');
        $this->assertSame($source, (new TemplateLocator($cascade))->locate('shell/y', 'default')?->path);
        $engine = $newEngine($cascade);
        CountingFileWrapper::start();
        try {
            $first = $engine->render($located, [], $context);
            $afterFirst = CountingFileWrapper::statsOf($source);
            $second = $engine->render($located, [], $context);
            $afterSecond = CountingFileWrapper::statsOf($source);
        } finally {
            CountingFileWrapper::stop();
        }

        $this->assertSame('plain', $first);
        $this->assertSame('plain', $second);
        $this->assertLessThanOrEqual(1, $afterFirst, 'the key and the freshness check look at the file once between them (auto_reload made one look before)');
        $this->assertSame($afterFirst, $afterSecond, 'a template already loaded in the process is not looked at again');
    }

    public function testEveryFunctionAndFilterIsAMethodOfTheExtension(): void
    {
        $extension = $this->extension();
        $callables = [];
        foreach ($extension->getFunctions() as $function) {
            $callables['function ' . $function->getName()] = $function->getCallable();
        }
        foreach ($extension->getFilters() as $filter) {
            $callables['filter ' . $filter->getName()] = $filter->getCallable();
        }

        $this->assertNotEmpty($callables);
        foreach ($callables as $label => $callable) {
            $this->assertInstanceOf(\Closure::class, $callable, $label);
            $reflection = new \ReflectionFunction($callable);
            $this->assertStringNotContainsString('{closure', $reflection->getName(), $label . ' is a closure written in the extension: Twig looks it up at run time');
            $owner = $reflection->getClosureThis() ?? $reflection->getClosureCalledClass()?->getName();
            $this->assertTrue($owner === $extension || $owner === IdnoTwigExtension::class, $label . ' is a method of the extension (a call is compiled to a call of the method)');
        }
    }

    public function testATemplateIsDrawnWithoutBuildingTheExtensions(): void
    {
        $directory = $this->root . '/twig-cache';
        $template = "{{ site_url('a') }} {{ t('Hi') }} {{ setting('title') }} {{ url_with_var('offset', 5) }} {{ is_logged_in() ? 'in' : 'out' }} {{ 'https://e.example/x'|http_url }} {{ 'a b'|autop }}";

        // The first environment compiles the template, which needs everything of the extensions
        $first = $this->environment($directory, $template);
        $expected = $first->render('a.html.twig');
        $this->assertTrue(self::initialised($first), 'compiling a template builds the extensions');
        $this->assertStringContainsString('https://site.example/a', $expected);

        // A request that finds the compiled file draws it from the calls the file holds
        $second = $this->environment($directory, $template);
        $this->assertSame($expected, $second->render('a.html.twig'));
        $this->assertFalse(self::initialised($second), 'drawing a compiled template looks no function or filter up: Twig built every function, filter, tag and operator of every extension for the first one it looked up');
    }

    public function testAPlainMethodCallIsCompiledToACallOfTheExtension(): void
    {
        $twig = $this->environment($this->root . '/c', '{{ o.getName() }}{{ o.getName(1, 2) }}{{ o?.getName() }}{{ o.getName() is defined ? 1 : 0 }}{{ o.name }}{{ o.name() }}');
        $php = $twig->compileSource(new Source('{{ o.getName() }}{{ o.getName(1, 2) }}{{ o?.getName() }}{{ o.getName() is defined ? 1 : 0 }}{{ o.name }}{{ o.name() }}', 'a.html.twig'));

        $this->assertSame(2 + 1, substr_count($php, '->callMethod('), 'o.getName(), o.getName(1, 2) and o.name() are calls of the extension');
        $this->assertSame(3, substr_count($php, 'CoreExtension::getAttribute('), 'a null-safe call, an `is defined` test and a property are compiled as Twig does');
    }

    /**
     * @return array<string, array{mixed}> Each value a template may call a method on, named for its kind (objects, null, an array, a string).
     */
    public static function objects(): array
    {
        $callable = new class {
            /** A public method a template may call. */
            public function getName(mixed ...$a): string
            {
                return 'public' . implode(',', $a);
            }

            /** A public method a template may call. */
            public function isReady(): bool
            {
                return true;
            }

            /** A private method a template must not reach. */
            private function secret(): string
            {
                return 'private';
            }

            /** Answers any other method name, as a magic call. */
            public function __call(string $name, array $arguments): string
            {
                return 'magic ' . $name;
            }
        };
        $plain = new class {
            /** A public method a template may call. */
            public function getName(): string
            {
                return 'plain';
            }

            /** A protected method a template must not reach. */
            protected function hidden(): string
            {
                return 'protected';
            }
        };

        return ['public method' => [$plain], 'object with __call' => [$callable], 'null' => [null], 'array' => [['getName' => 1]], 'string' => ['text'], 'closure' => [static fn (): string => 'closure']];
    }

    /**
     * Checks that the extension's fast method call gives what Twig's own attribute access gives, for each kind of value.
     *
     * @dataProvider objects
     */
    public function testTheFastMethodCallAnswersWhatTwigsAttributeAccessAnswers(mixed $object): void
    {
        $extension = $this->extension();
        $twig = new Environment(new ArrayLoader([]), ['cache' => false]);
        $source = new Source('', 'a');
        foreach (['getName', 'getname', 'name', 'isReady', 'ready', 'secret', 'hidden', 'missing', '__invoke'] as $name) {
            foreach ([[], ['x', 2]] as $arguments) {
                foreach ([true, false] as $ignoreStrictCheck) {
                    $expected = \Twig\Extension\CoreExtension::getAttribute($twig, $source, $object, $name, $arguments, \Twig\Template::METHOD_CALL, false, $ignoreStrictCheck, false, 1);
                    $this->assertSame($expected, $extension->callMethod($object, $name, $arguments, $twig, $source, $ignoreStrictCheck, 1), $name . ' on ' . get_debug_type($object));
                }
            }
        }
    }

    public function testAMissingMethodIsAnErrorWhenVariablesAreStrict(): void
    {
        $twig = new Environment(new ArrayLoader([]), ['cache' => false, 'strict_variables' => true]);
        $this->expectException(\Twig\Error\RuntimeError::class);
        $this->extension()->callMethod(new \stdClass(), 'getNothing', [], $twig, new Source('', 'a'), false, 1);
    }

    public function testATemplateIsLoadedOnceForTheFileItIsDrawnFrom(): void
    {
        $file = $this->file('core/templates/default/x.html.twig', 'x {{ a }}');
        $cascade = new TemplateCascade($this->root . '/core');
        $built = 0;
        $engine = new TwigTemplateEngine(function () use ($cascade, &$built): Environment {
            ++$built;
            $twig = new Environment(new CascadeTwigLoader($cascade), ['cache' => false]);
            $twig->addExtension($this->extension());

            return $twig;
        });
        $context = $this->createStub(PhpTemplateContext::class);
        $located = new LocatedTemplate($file, 'twig', 'default', $this->root . '/core', 'default/x.html.twig');

        $this->assertSame('x 1', $engine->render($located, ['a' => 1], $context));
        $this->assertSame('x 2', $engine->render($located, ['a' => 2], $context));
        $this->assertSame(1, $built, 'the second draw asks Twig for nothing');
    }

    public function testASandboxKeepsTheMethodChecks(): void
    {
        $object = new class {
            /** A public method a template may call. */
            public function hello(): string
            {
                return 'hello';
            }
        };
        $sandbox = static fn (): SandboxExtension => new SandboxExtension(new SecurityPolicy([], ['escape'], [], [], ['include']), true);
        $templates = ['a' => '{{ c.hello() }}', 'outer' => '{{ include("inner", sandboxed = true) }}', 'inner' => '{{ c.hello() }}'];

        $global = new Environment(new ArrayLoader($templates), ['cache' => false]);
        $global->addExtension($this->extension());
        $global->addExtension($sandbox());
        try {
            $global->render('a', ['c' => $object]);
            $this->fail('a global sandbox allows no method');
        } catch (SecurityNotAllowedMethodError) {
            $this->addToAssertionCount(1);
        }

        $included = new Environment(new ArrayLoader($templates), ['cache' => false]);
        $included->addExtension($this->extension());
        $included->addExtension(new SandboxExtension(new SecurityPolicy([], ['escape'], [], [], ['include']), false));
        try {
            $included->render('outer', ['c' => $object]);
            $this->fail('a sandboxed include allows no method');
        } catch (SecurityNotAllowedMethodError) {
            $this->addToAssertionCount(1);
        }

        $none = new Environment(new ArrayLoader($templates), ['cache' => false]);
        $none->addExtension($this->extension());
        $this->assertStringContainsString('callMethod(', $none->compileSource(new Source($templates['a'], 'a')), 'without the sandbox extension the fast path is compiled');
        $this->assertStringNotContainsString('callMethod(', $global->compileSource(new Source($templates['a'], 'a')), 'with it the node is Twig\'s');
    }

    public function testOnlyAnExactCasePublicMethodTakesTheFastPath(): void
    {
        $getter = new class {
            /** A public method whose name is all lower case. */
            public function foobar(): string
            {
                return 'method';
            }

            /** A getter with a similar name in camel case, which Twig looks for first. */
            public function getFooBar(): string
            {
                return 'getter';
            }
        };
        $magic = new class {
            /** A protected method a template must not reach. */
            protected function hidden(): string
            {
                return 'protected';
            }

            /** A private method a template must not reach. */
            private function secret(): string
            {
                return 'private';
            }

            /** Fails every call that no method answers, so that the fast path's handling of such a failure shows. */
            public function __call(string $name, array $arguments): never
            {
                throw new \BadMethodCallException($name);
            }
        };
        $render = function (string $template, array $vars, bool $strict) {
            $twig = new Environment(new ArrayLoader(['a' => $template]), ['cache' => false, 'strict_variables' => $strict]);
            $twig->addExtension($this->extension());

            return $twig->render('a', $vars);
        };

        $this->assertSame('getter', $render('{{ a.fooBar() }}', ['a' => $getter], false), 'Twig looks the exact name up first, and it is the getter\'s shorthand');
        $this->assertSame('method', $render('{{ a.foobar() }}', ['a' => $getter], false));
        $this->assertSame('', $render('{{ m.hidden() }}{{ m.secret() }}{{ m.HIDDEN() }}', ['m' => $magic], false), '__call() failing is Twig\'s null when variables are not strict');
        $this->expectException(\Twig\Error\RuntimeError::class);
        $render('{{ m.hidden() }}', ['m' => $magic], true);
    }

    public function testAPrivateMethodOfTheExtensionIsNotCalledByATemplateThatHoldsIt(): void
    {
        $extension = $this->extension();
        $twig = new Environment(new ArrayLoader(['a' => '{{ e.templateContext() }}{{ e.variablesOf() }}']), ['cache' => false]);
        $twig->addExtension($extension);

        $this->assertSame('', $twig->render('a', ['e' => $extension]), 'a private or static helper of the extension is no template method');
    }

    public function testTheCaseOfAMethodNameIsKept(): void
    {
        $object = new class {
            /** A public method a template may call, whatever the case of its name in the template. */
            public function getName(): string
            {
                return 'x';
            }
        };
        $twig = new Environment(new ArrayLoader(['a' => '{{ o.GETNAME() }}|{{ o.getname() }}|{{ o.getName() }}']), ['cache' => false]);
        $twig->addExtension($this->extension());

        $this->assertSame('x|x|x', $twig->render('a', ['o' => $object]));
    }

    /** Whether the environment has built every function, filter, tag and operator of its extensions. */
    private static function initialised(Environment $twig): bool
    {
        // ExtensionSet::isInitialized() is also true once a template is loaded: the property is the one that says every function, filter, tag
        // and operator was built
        $set = (new \ReflectionProperty(Environment::class, 'extensionSet'))->getValue($twig);

        return (bool) (new \ReflectionProperty($set, 'initialized'))->getValue($set);
    }

    /** The Idno Twig extension, over an English translator and a double of the template helpers. */
    private function extension(): IdnoTwigExtension
    {
        return new IdnoTwigExtension(new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale the translator reports. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Gives the text back untranslated. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        }, new TemplateHelpersDouble(), new RequestStack(), new \Idno\Translation\LocalDates(), new \Idno\Templating\AssetVersions(dirname(__DIR__, 3)));
    }

    /** A Twig environment that compiles into a cache directory the given template under the name `a.html.twig`, with the Idno extension. */
    private function environment(string $cache, string $template): Environment
    {
        $twig = new Environment(new ArrayLoader(['a.html.twig' => $template]), ['cache' => new FilesystemCache($cache), 'autoescape' => 'name', 'auto_reload' => false]);
        $twig->addExtension($this->extension());

        return $twig;
    }
}
