<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\PhpTemplateContext;
use Idno\Templating\PhpTemplateEngine;
use Idno\Templating\SlotRegistry;
use Idno\Templating\TemplateCascade;
use Idno\Templating\TemplateLocator;
use Idno\Templating\TemplateRenderer;
use PHPUnit\Framework\TestCase;

/**
 * The order a draw takes its contributions in, on templates that print `<type>/<name>|`.
 */
final class TemplateRendererTest extends TestCase
{
    private string $core;
    private SlotRegistry $slots;
    private TemplateRenderer $renderer;
    private PhpTemplateContext $context;

    /** Writes the test templates into a temporary core directory and makes the renderer, its slots and a stand-in template context. */
    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/idno-renderer-' . bin2hex(random_bytes(6));
        $this->core = $root . '/core';
        foreach (['default/x', 'default/e', 'default/e2', 'default/p1', 'default/p2', 'default/r', 'default/only-default', 'default/empty', 'default/zero', 'default/vars', 'default/throws', 'alt/x', 'alt/etype', 'alt/r2', 'default/estar', 'default/setvar', 'default/showv', 'default/settype', 'default/nofallback', 'alt/typed'] as $name) {
            if (!is_dir(dirname($this->core . '/templates/' . $name))) {
                mkdir(dirname($this->core . '/templates/' . $name), 0700, true);
            }
            $body = match (true) {
                $name === 'default/empty' => '',
                $name === 'default/zero' => '0',
                $name === 'default/vars' => '<?php echo "a=", $a ?? "unset", " t=", get_class($t), " same=", var_export($t === $this, true), "|";',
                $name === 'default/setvar' => '<?php $this->vars["v"] = "set"; echo "setvar|";',
                $name === 'default/showv' => '<?php echo "showv:", $v ?? "unset", "|";',
                $name === 'default/settype' => '<?php $this->type = "alt"; echo "settype|";',
                $name === 'default/nofallback' => '<?php $this->fallback = false; echo "nofallback|";',
                $name === 'default/throws' => '<?php echo "partial"; throw new \RuntimeException("thrown");',
                default => $name . '|',
            };
            file_put_contents($this->core . '/templates/' . $name . '.tpl.php', $body);
        }
        $this->slots = new SlotRegistry();
        $this->renderer = new TemplateRenderer(new TemplateLocator(new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine());
        $this->context = new class () implements PhpTemplateContext {
            public array $vars = [];
            public string $type = 'default';
            public bool $fallback = true;

            /** Answers the context itself. */
            public function withVars(array $vars): static
            {
                return $this;
            }

            /** Removes the named variables from the context's variables. */
            public function forgetVariables(array $names): void
            {
                foreach ($names as $name) {
                    unset($this->vars[$name]);
                }
            }

            /** The class a template runs as. */
            public function phpTemplateScope(): string
            {
                return self::class;
            }

            /**
             * Answers an empty string.
             *
             * @param string $templateName The template asked for.
             * @param bool $returnBlank Whether an empty result is acceptable.
             * @return string an empty string
             */
            public function draw($templateName, $returnBlank = true)
            {
                return '';
            }

            /**
             * Answers an empty string.
             *
             * @param string $name The slot asked for.
             * @return string an empty string
             */
            public function drawSlot($name)
            {
                return '';
            }
        };
    }

    /** Stops tracing and removes the temporary directory. */
    protected function tearDown(): void
    {
        TemplateRenderer::$trace = null;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($this->core), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir(dirname($this->core));
    }

    /**
     * Draws the template through the renderer with the test's context.
     *
     * @param array<string, mixed> $vars The variables the template is drawn with.
     */
    private function draw(string $name, string $type = 'default', array $vars = [], bool $contributions = true, bool $fallback = true, bool $replacements = true): ?string
    {
        return $this->renderer->draw($name, $vars, $type, $this->context, $contributions, $fallback, $replacements);
    }

    public function testTheTemplateIsDrawn(): void
    {
        $this->assertSame('default/x|', $this->draw('x'));
    }

    public function testExtensionsComeBeforeTheBaseTemplate(): void
    {
        $this->slots->extend('x', 'e');

        $this->assertSame('default/e|default/x|', $this->draw('x'));
    }

    public function testPrependsComeFirstAndToFrontReordersThem(): void
    {
        $this->slots->extend('x', 'e');
        $this->slots->prepend('x', 'p1');
        $this->slots->prepend('x', 'p2');
        $this->assertSame('default/p1|default/p2|default/e|default/x|', $this->draw('x'));

        $this->slots->prepend('x', 'e2', true);
        $this->assertSame('default/e2|default/p1|default/p2|default/e|default/x|', $this->draw('x'));
    }

    public function testStarTypeExtensionsComeBeforeCurrentTypeOnes(): void
    {
        $this->slots->extend('x', 'etype', false, 'alt');
        $this->slots->extend('x', 'estar');
        $this->slots->extend('x', 'e', false, 'other');

        $this->assertSame('default/estar|alt/etype|alt/x|', $this->draw('x', 'alt'));
    }

    public function testReplacementSuppressesTheBaseAndKeepsExtensions(): void
    {
        $this->slots->replace('x', 'r');
        $this->slots->extend('x', 'e');

        $this->assertSame('default/r|default/e|', $this->draw('x'));
        $this->assertSame('default/e|default/x|', $this->draw('x', 'default', [], true, true, false), 'unless replacements are ignored');
    }

    public function testTheStarReplacementThenTheTypesBothAreDrawn(): void
    {
        $this->slots->replace('x', 'r');
        $this->slots->replace('x', 'r2', 'alt');

        $this->assertSame('default/r|alt/r2|', $this->draw('x', 'alt'));
    }

    public function testContentComesLastAndAfterAReplacementToo(): void
    {
        $this->slots->extendWithContent('x', '<c1>');
        $this->slots->extendWithContent('x', '<c2>');
        $this->slots->extend('x', 'e');
        $this->assertSame('default/e|default/x|<c1><c2>', $this->draw('x'));

        $this->slots->replace('x', 'r');
        $this->assertSame('default/r|default/e|<c1><c2>', $this->draw('x'));
    }

    public function testContributionsAreDrawnWithoutTheirOwnContributions(): void
    {
        $this->slots->extend('x', 'e');
        $this->slots->extend('e', 'e2');
        $this->slots->prepend('e', 'p1');
        $this->slots->extendWithContent('e', '<c>');

        $this->assertSame('default/e|default/x|', $this->draw('x'));
        $this->assertSame('default/p1|default/e2|default/e|<c>', $this->draw('e'));
    }

    public function testWithoutContributionsOnlyTheFileIsDrawn(): void
    {
        $this->slots->extend('x', 'e');
        $this->slots->extendWithContent('x', '<c>');

        $this->assertSame('default/x|', $this->draw('x', 'default', [], false));
    }

    public function testAnExtensionOfATemplateThatDoesNotExistIsStillDrawn(): void
    {
        $this->slots->extend('ghost', 'e');

        $this->assertSame('default/e|', $this->draw('ghost'));
    }

    public function testNothingDrawnIsNull(): void
    {
        $this->slots->extend('x', 'nope');

        $this->assertNull($this->draw('nope'));
        $this->assertNull($this->draw('../x'));
        $this->assertNull($this->draw(''));
        $this->assertSame('default/x|', $this->draw('x'), 'a missing extension draws nothing and keeps the rest');
        $this->assertNull($this->draw('nope', 'default', [], false));
    }

    public function testATemplateThatPrintsNothingIsEmptyWithoutContributionsAndNullWithThem(): void
    {
        $this->assertSame('', $this->draw('empty', 'default', [], false));
        $this->assertNull($this->draw('empty'));
        $this->assertSame('0', $this->draw('zero'), 'the caller decides that `0` is nothing');
    }

    public function testTheTypeFallsBackToDefaultUnlessAskedNot(): void
    {
        $this->assertSame('default/only-default|', $this->draw('only-default', 'alt'));
        $this->assertNull($this->draw('only-default', 'alt', [], true, false));
    }

    public function testAMissingTypeDirectoryFallsBackToo(): void
    {
        $this->assertSame('default/x|', $this->draw('x', 'rss'));
    }

    public function testVariablesAreInScopeAndThisAndTAreTheContext(): void
    {
        $out = $this->draw('vars', 'default', ['a' => 1]);

        $this->assertSame('a=1 t=' . get_class($this->context) . ' same=true|', $out);
        $this->assertSame('a=unset t=' . get_class($this->context) . ' same=true|', $this->draw('vars'));
    }

    public function testAnExceptionInATemplatePropagatesAndLeavesNoBufferOpen(): void
    {
        $level = ob_get_level();
        try {
            $this->draw('throws');
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('thrown', $e->getMessage());
        }
        $this->assertSame($level, ob_get_level(), 'the buffer the render opened is closed, and no other');
    }

    public function testABufferTheRenderDidNotOpenIsLeftAlone(): void
    {
        ob_start();
        echo 'outer';
        try {
            $this->draw('throws');
        } catch (\RuntimeException) {
        }
        $this->assertSame('outer', ob_get_clean());
    }

    public function testTheTraceHookIsCalledForEachFileLookedFor(): void
    {
        $lines = [];
        TemplateRenderer::$trace = static function (string $type, string $name, string $path) use (&$lines): void {
            $lines[] = [$type, $name, $path];
        };
        $this->slots->extend('x', 'e');

        $this->draw('x', 'alt');
        $this->draw('nope');
        $this->draw('../x');
        $this->draw('0');

        $this->assertSame([
            ['alt', 'e', $this->core . '/templates/default/e.tpl.php'],
            ['alt', 'x', $this->core . '/templates/alt/x.tpl.php'],
            ['default', 'nope', '-'],
            ['default', '0', '-'],
        ], $lines, 'a refused name is not traced');
    }

    /**
     * Draws with the variables, type and fallback read from the context each time they are asked for, as the site's own page does,
     * after setting the context to the given type.
     */
    private function drawLive(string $name, string $type = 'default'): ?string
    {
        $context = $this->context;
        $context->vars = [];
        $context->type = $type;
        $context->fallback = true;

        return $this->renderer->draw($name, static fn () => $context->vars, static fn () => $context->type, $context, true, static fn () => $context->fallback);
    }

    public function testAVariableAnExtensionSetsIsSeenByTheTemplateDrawnAfterIt(): void
    {
        $this->slots->extend('showv', 'setvar');

        $this->assertSame('setvar|showv:set|', $this->drawLive('showv'));
    }

    public function testAPrependThatChangesTheTypeChangesWhereLaterFilesAreFound(): void
    {
        $this->slots->prepend('typed', 'settype');
        $this->slots->extend('typed', 'etype', false, 'alt');

        $this->assertSame('settype|alt/etype|alt/typed|', $this->drawLive('typed'));
    }

    public function testAPrependThatTurnsTheFallbackOffIsSeenByLaterFiles(): void
    {
        $this->slots->prepend('only-default', 'nofallback');

        $this->assertSame('nofallback|', $this->drawLive('only-default', 'alt'), 'the base is only in default');
    }

    public function testWithSlotsReadsAnotherRegistry(): void
    {
        $other = new SlotRegistry();
        $other->extend('x', 'e2');
        $this->slots->extend('x', 'e');

        $renderer = $this->renderer->withSlots($other);

        $this->assertSame('default/e2|default/x|', $renderer->draw('x', [], 'default', $this->context));
        $this->assertSame('default/e|default/x|', $this->draw('x'), 'the original is unchanged');
    }

    public function testDrawSlotDrawsContributionsOnly(): void
    {
        $this->slots->extend('x', 'e');
        $this->slots->extend('x', 'etype', false, 'alt');
        $this->slots->extend('x', 'e2', false, 'other');
        $this->slots->prepend('x', 'p1');
        $this->slots->replace('x', 'r');
        $this->slots->extendWithContent('x', '<c>');

        $this->assertSame('default/p1|default/e|<c>', $this->renderer->drawSlot('x', [], 'default', $this->context));
        $this->assertSame('default/p1|default/e|alt/etype|<c>', $this->renderer->drawSlot('x', [], 'alt', $this->context));
        $this->assertSame('', $this->renderer->drawSlot('nothing', [], 'default', $this->context));
    }

    /**
     * A file of a `modern` directory (a third-party plugin's, written for the retired Twenty26 theme) still wins on a web
     * page; the first one a process draws logs one line that names it, however many are drawn and by however many copies
     * of the renderer (a template object draws through a copy of its own).
     */
    public function testTheFirstModernFileDrawnLogsOneDeprecationNamingIt(): void
    {
        $plugin = dirname($this->core) . '/plugin';
        mkdir($plugin . '/templates/modern', 0700, true);
        file_put_contents($plugin . '/templates/modern/x.tpl.php', 'modern/x|');
        file_put_contents($plugin . '/templates/modern/e.tpl.php', 'modern/e|');
        $cascade = new TemplateCascade($this->core);
        $cascade->addBase($plugin);
        $lines = [];
        $logger = new class ($lines) extends \Psr\Log\AbstractLogger {
            /** Keeps the list the lines go into. */
            public function __construct(public array &$lines)
            {
            }

            /**
             * Adds the level and message to the list, as `level: message`.
             *
             * @param mixed $level The severity of the line (a PSR-3 level name).
             */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        $renderer = new TemplateRenderer(new TemplateLocator($cascade), $this->slots, new PhpTemplateEngine(), null, static fn () => $logger);

        $this->assertSame('modern/x|', $renderer->draw('x', [], 'default', $this->context), 'the modern file wins on a web page');
        $this->assertSame('modern/e|', $renderer->withSlots(new SlotRegistry())->draw('e', [], 'default', $this->context), 'a copy of the renderer');
        $this->assertSame('default/p1|', $renderer->draw('p1', [], 'default', $this->context), 'a default file logs nothing');

        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('warning: Deprecated: ', $lines[0]);
        $this->assertStringContainsString($plugin . '/templates/modern/x.tpl.php', $lines[0], 'it names the file');
    }

    /**
     * A third-party plugin written for the Twenty26 theme registered extensions and replacements for the type `modern`
     * (`extendTemplate($name, $extension, false, 'modern')`). The type of a web page is `default` now, so they apply to it, with
     * one deprecation line; a feed never gets them.
     */
    public function testRegistrationsForTheModernTypeApplyToAWebPageWithOneDeprecationLine(): void
    {
        $lines = [];
        $logger = new class ($lines) extends \Psr\Log\AbstractLogger {
            /** Keeps the list the lines go into. */
            public function __construct(public array &$lines)
            {
            }

            /**
             * Adds the level and message to the list, as `level: message`.
             *
             * @param mixed $level The severity of the line (a PSR-3 level name).
             */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        $renderer = new TemplateRenderer(new TemplateLocator(new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine(), null, static fn () => $logger);
        $this->slots->extend('x', 'e', false, 'modern');
        $this->slots->replace('p1', 'r', 'modern');

        $this->assertSame('default/e|default/x|', $renderer->draw('x', [], 'default', $this->context), 'the extension registered for modern follows the page');
        $this->assertSame('default/r|', $renderer->draw('p1', [], 'default', $this->context), 'and so does the replacement');
        $this->assertSame('default/e|', $renderer->drawSlot('x', [], 'default', $this->context));
        $this->assertSame('default/x|', $renderer->draw('x', [], 'rss', $this->context), 'a feed gets none of them');
        $this->assertCount(1, $lines, 'one line');
        $this->assertStringStartsWith('warning: Deprecated: ', $lines[0]);
        $this->assertStringContainsString('modern', $lines[0]);
    }

    /**
     * A renderer that logs to the list, with the core directory unless a cascade is given.
     *
     * @param list<string> $lines The list the logged lines are added to, by reference, as `level: message`.
     */
    private function loggingRenderer(array &$lines, ?TemplateCascade $cascade = null): TemplateRenderer
    {
        $logger = new class ($lines) extends \Psr\Log\AbstractLogger {
            /** Keeps the list the lines go into. */
            public function __construct(public array &$lines)
            {
            }

            /**
             * Adds the level and message to the list, as `level: message`.
             *
             * @param mixed $level The severity of the line (a PSR-3 level name).
             */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };

        return new TemplateRenderer(new TemplateLocator($cascade ?? new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine(), null, static fn () => $logger);
    }

    /**
     * Before the `modern` type was folded into the web page a page applied the registrations of `*` and of `modern`, or of `*`
     * and `default`, never both: a plugin that registered the same name for both gets the `modern` ones only.
     */
    public function testANameWithModernRegistrationsAppliesNoDefaultOnes(): void
    {
        $lines = [];
        $renderer = $this->loggingRenderer($lines);
        $this->slots->replace('p1', 'p2', 'default');
        $this->slots->replace('p1', 'r', 'modern');
        $this->slots->extend('x', 'e', false, 'default');
        $this->slots->extend('x', 'e2', false, 'modern');

        $this->assertSame('default/r|', $renderer->draw('p1', [], 'default', $this->context), 'the replacement for modern, not both');
        $this->assertSame('default/e2|default/x|', $renderer->draw('x', [], 'default', $this->context), 'the extension for modern, not both');
        $this->assertSame('default/e2|', $renderer->drawSlot('x', [], 'default', $this->context));
    }

    public function testANameWithOnlyDefaultRegistrationsIsUnaffected(): void
    {
        $lines = [];
        $renderer = $this->loggingRenderer($lines);
        $this->slots->replace('p1', 'r', 'default');
        $this->slots->extend('x', 'e', false, 'default');
        $this->slots->extend('e2', 'e', false, '*');

        $this->assertSame('default/r|', $renderer->draw('p1', [], 'default', $this->context));
        $this->assertSame('default/e|default/x|', $renderer->draw('x', [], 'default', $this->context));
        $this->assertSame('default/e|default/e2|', $renderer->draw('e2', [], 'default', $this->context));
        $this->assertSame([], $lines, 'nothing is deprecated');
    }

    public function testANonWebTypeNeverGetsModernRegistrations(): void
    {
        $lines = [];
        $renderer = $this->loggingRenderer($lines);
        $this->slots->extend('x', 'e', false, 'modern');
        $this->slots->extend('x', 'e2', false, 'rss');
        $this->slots->replace('p1', 'r', 'modern');

        $this->assertSame('default/e2|default/x|', $renderer->draw('x', [], 'rss', $this->context));
        $this->assertSame('default/p1|', $renderer->draw('p1', [], 'rss', $this->context));
        $this->assertSame([], $lines);
    }

    /**
     * The two deprecations (a `modern` directory, a `modern` registration) each log once a process: one does not hide the other.
     */
    public function testTheDirectoryAndTheRegistrationDeprecationsEachLogOnce(): void
    {
        $plugin = dirname($this->core) . '/plugin';
        mkdir($plugin . '/templates/modern', 0700, true);
        file_put_contents($plugin . '/templates/modern/e2.tpl.php', 'modern/e2|');
        $cascade = new TemplateCascade($this->core);
        $cascade->addBase($plugin);
        $lines = [];
        $renderer = $this->loggingRenderer($lines, $cascade);
        $this->slots->extend('x', 'e', false, 'modern');

        $renderer->draw('e2', [], 'default', $this->context);
        $renderer->draw('e2', [], 'default', $this->context);
        $renderer->draw('x', [], 'default', $this->context);
        $renderer->draw('x', [], 'default', $this->context);

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('is in a `modern` template directory', $lines[0]);
        $this->assertStringContainsString('registered for the `modern` template type', $lines[1]);
    }

    /**
     * Only a registration that was applied is deprecated: a replacement that a draw without replacements ignores, and a name the
     * slot has no extension for, log nothing.
     */
    public function testNoRegistrationLineWhenNothingRegisteredForModernWasApplied(): void
    {
        $lines = [];
        $renderer = $this->loggingRenderer($lines);
        $this->slots->replace('p1', 'r', 'modern');

        $this->assertSame('default/p1|', $renderer->draw('p1', [], 'default', $this->context, true, true, false), 'replacements are off');
        $this->assertSame('', $renderer->drawSlot('p1', [], 'default', $this->context), 'a slot draws no replacement');
        $this->assertSame([], $lines);

        $this->assertSame('default/r|', $renderer->draw('p1', [], 'default', $this->context));
        $this->assertCount(1, $lines);
    }

    public function testNothingIsLoggedForAFeedOrWithoutALogger(): void
    {
        $plugin = dirname($this->core) . '/plugin';
        mkdir($plugin . '/templates/modern', 0700, true);
        file_put_contents($plugin . '/templates/modern/x.tpl.php', 'modern/x|');
        $cascade = new TemplateCascade($this->core);
        $cascade->addBase($plugin);
        $calls = 0;
        $renderer = new TemplateRenderer(new TemplateLocator($cascade), $this->slots, new PhpTemplateEngine(), null, static function () use (&$calls) {
            ++$calls;

            return new \Psr\Log\NullLogger();
        });

        $this->assertSame('default/x|', $renderer->draw('x', [], 'rss', $this->context), 'a feed never draws a modern file');
        $this->assertSame(0, $calls);
        $this->assertSame('modern/x|', (new TemplateRenderer(new TemplateLocator($cascade), $this->slots, new PhpTemplateEngine()))->draw('x', [], 'default', $this->context), 'no logger, no line, no error');
    }

    public function testATwigFileWithNoTwigEngineIsAnErrorNotPhp(): void
    {
        $twig = $this->core . '/templates/default/t.html.twig';
        file_put_contents($twig, '<?php echo "executed";');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('no Twig engine');
        $this->draw('t');
    }

    public function testATwigFileIsRenderedByTheTwigEngine(): void
    {
        file_put_contents($this->core . '/templates/default/t.html.twig', '{{ a }}');
        $engine = new class () implements \Idno\Templating\TemplateEngine {
            /** Answers `twig:`, the template's logical name and the variables as JSON. */
            public function render(\Idno\Templating\LocatedTemplate $template, mixed $vars, PhpTemplateContext $context): string
            {
                return 'twig:' . $template->logicalName . ':' . json_encode($vars);
            }
        };
        $renderer = new TemplateRenderer(new TemplateLocator(new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine(), $engine);
        $trace = [];
        TemplateRenderer::$trace = static function (string $type, string $name, string $path) use (&$trace): void {
            $trace[] = [$type, $name, basename($path)];
        };

        $this->assertSame('twig:default/t.html.twig:{"a":1}', $renderer->draw('t', ['a' => 1], 'default', $this->context));
        $this->assertSame([['default', 't', 't.html.twig']], $trace);
    }

    public function testADoubledSlashNameWithOnlyATwigFileDrawsNothingAndWithBothDrawsPhp(): void
    {
        mkdir($this->core . '/templates/default/a', 0700, true);
        file_put_contents($this->core . '/templates/default/a/b.html.twig', '{{ a }}');
        $engine = new class () implements \Idno\Templating\TemplateEngine {
            /** Fails: it must not be asked to render this name. */
            public function render(\Idno\Templating\LocatedTemplate $template, mixed $vars, PhpTemplateContext $context): string
            {
                throw new \LogicException('the Twig engine is not offered a name the loader refuses');
            }
        };
        $renderer = new TemplateRenderer(new TemplateLocator(new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine(), $engine);

        $this->assertNull($renderer->draw('a//b', [], 'default', $this->context), 'only a Twig file: not found');

        file_put_contents($this->core . '/templates/default/a/b.tpl.php', 'php b|');
        $renderer = new TemplateRenderer(new TemplateLocator(new TemplateCascade($this->core)), $this->slots, new PhpTemplateEngine(), $engine);
        $this->assertSame('php b|', $renderer->draw('a//b', [], 'default', $this->context), 'the .tpl.php file is drawn');
    }
}
