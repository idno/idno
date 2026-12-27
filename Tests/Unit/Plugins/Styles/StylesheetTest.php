<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Styles;

use IdnoPlugins\Styles\Service\Stylesheet;
use PHPUnit\Framework\TestCase;

/**
 * The version of a stylesheet, which names its address.
 */
final class StylesheetTest extends TestCase
{
    /**
     * The version names the CSS: the same text the same version, any change another. Catches: a changed stylesheet keeping its address (so a kept copy
     * is shown), or an unchanged one getting a new address on every save.
     */
    public function testTheVersionFollowsTheCss(): void
    {
        $this->assertSame(Stylesheet::versionOf('a { color: red; }'), Stylesheet::versionOf('a { color: red; }'));
        $this->assertNotSame(Stylesheet::versionOf('a { color: red; }'), Stylesheet::versionOf('a { color: blue; }'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', Stylesheet::versionOf(''));
    }
}
