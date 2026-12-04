<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * A bundled plugin's `Main` runs its registration methods on every request, the console and the queue worker included: while registering it
 * sends no header and reads neither the request, the session nor the current user. The code of a closure or arrow function defined there runs
 * later, when its event fires, and is not registration. Catches a plugin that sends a header from the command line or outside any response,
 * or that decides what to register by who is looking.
 */
final class PluginRegistrationRulesTest extends TestCase
{
    private const METHODS = ['init', 'registerPages', 'registerEventHooks', 'registerTranslations', 'registerContentTypes'];

    /** Functions and methods that may not be called */
    private const CALLS = ['header', 'currentUser', 'currentPage', 'session'];

    /** Variables that may not be read */
    private const VARIABLES = ['$_SERVER', '$_GET', '$_POST', '$_SESSION', '$_REQUEST', '$_COOKIE'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function mains(): array
    {
        $files = [];
        foreach (glob(dirname(__DIR__, 2) . '/IdnoPlugins/*/Main.php') ?: [] as $file) {
            $files[basename(dirname($file))] = [$file];
        }

        return $files;
    }

    /**
     * @dataProvider mains
     */
    public function testNoBundledMainSendsHeadersOrReadsTheRequestWhileRegistering(string $file): void
    {
        $this->assertSame([], self::violations((string) file_get_contents($file)), basename(dirname($file)) . "'s Main does these while registering");
    }

    public function testTheScanSeesTheBundledPluginsAndWhatItLooksFor(): void
    {
        $this->assertGreaterThan(10, count(self::mains()));
        $found = self::violations(<<<'PHP'
            <?php
            class A {
                function registerPages() { header('X: y'); $x = $_SERVER['a']; Idno::site()->session()->currentUser(); }
                function registerEventHooks() {
                    $ok = function () { header('X: y'); };
                    $also = static function (int $a) use ($ok): void { header('X: y'); };
                    $fn = fn ($e) => header('X: ' . $e);
                    $list = [fn () => header('X: y'), 'k' => 1];
                    $bad = fn () => 1; session();
                }
                function other() { header('X: y'); }
            }
            PHP);
        $this->assertSame(['registerPages: header', 'registerPages: $_SERVER', 'registerPages: session', 'registerPages: currentUser', 'registerEventHooks: session'], $found);
    }

    /**
     * @return list<string> each as `method: what`
     */
    private static function violations(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $text = static fn (int $i): string => is_array($tokens[$i] ?? null) ? $tokens[$i][1] : (string) ($tokens[$i] ?? '');
        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION || !is_array($tokens[$i + 1] ?? null) || !in_array($tokens[$i + 1][1], self::METHODS, true)) {
                continue;
            }
            $method = $tokens[$i + 1][1];
            $open = $i + 2;
            while ($open < $count && $text($open) !== '{') {
                $open++;
            }
            $depth = 0;
            for ($j = $open; $j < $count; $j++) {
                $t = $text($j);
                if ($t === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($t === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_FUNCTION && in_array($text($j + 1), ['(', '&'], true)) {
                    $j = self::endOfClosure($tokens, $j);
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_FN) {
                    $j = self::endOfArrow($tokens, $j);
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE && in_array($t, self::VARIABLES, true)) {
                    $found[] = $method . ': ' . $t;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && in_array(strtolower($t), array_map('strtolower', self::CALLS), true) && $text($j + 1) === '(') {
                    $found[] = $method . ': ' . $t;
                }
            }
            $i = $j;
        }

        return $found;
    }

    /**
     * The index of the closing brace of the closure that starts at `function`.
     *
     * @param array<int, mixed> $tokens
     */
    private static function endOfClosure(array $tokens, int $at): int
    {
        $n = count($tokens);
        $j = $at + 1;
        while ($j < $n && !(is_string($tokens[$j]) && $tokens[$j] === '{')) {
            $j++;
        }
        $depth = 0;
        for (; $j < $n; $j++) {
            $t = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if ($t === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($t === '}' && --$depth === 0) {
                return $j;
            }
        }

        return $n;
    }

    /**
     * The index of the last token of the arrow function that starts at `fn`: the expression ends at a `,`, `;` or closing bracket that
     * the arrow function did not open.
     *
     * @param array<int, mixed> $tokens
     */
    private static function endOfArrow(array $tokens, int $at): int
    {
        $n = count($tokens);
        $j = $at + 1;
        while ($j < $n && !(is_array($tokens[$j]) && $tokens[$j][0] === T_DOUBLE_ARROW)) {
            $j++;
        }
        $depth = 0;
        for ($j++; $j < $n; $j++) {
            $t = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if (in_array($t, ['(', '[', '{'], true) || (is_array($tokens[$j]) && $tokens[$j][0] === T_CURLY_OPEN)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    return $j - 1;
                }
                $depth--;
            } elseif ($depth === 0 && ($t === ',' || $t === ';')) {
                return $j - 1;
            }
        }

        return $n;
    }
}
