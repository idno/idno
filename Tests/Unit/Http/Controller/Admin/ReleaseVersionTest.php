<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\ReleaseVersion;
use PHPUnit\Framework\TestCase;

/**
 * Reading the version file the project publishes: its version and build are read, and nothing a remote server controls is passed on unchecked.
 */
final class ReleaseVersionTest extends TestCase
{
    /** Catches: the notice that a newer version exists being shown for a version file in the format the project publishes (quoted version, ten-digit build). */
    public function testTheFileTheProjectPublishesIsRead(): void
    {
        $this->assertSame(['version' => '2.0.1', 'build' => '2026112801'], ReleaseVersion::parse("version = '2.0.1'\nbuild = 2026112801\n"));
        $this->assertSame(['version' => '2.0.0-beta1', 'build' => null], ReleaseVersion::parse("version = '2.0.0-beta1'\n"));
    }

    /**
     * Catches: text a remote server controls (markup, a very long value, an interpolated variable, a page of HTML, an empty answer) being shown to an
     * administrator, or stored, as if it were a version.
     *
     * @dataProvider notVersions
     */
    public function testAnythingThatIsNotAVersionIsRefused(string $body): void
    {
        $this->assertNull(ReleaseVersion::parse($body));
    }

    /** @return array<string, array{string}> */
    public static function notVersions(): array
    {
        return [
            'empty' => [''],
            'html' => ['<!doctype html><html><body>Not found</body></html>'],
            'markup in the version' => ["version = '<script>alert(1)</script>'\nbuild = 2026112801\n"],
            'no version' => ["build = 2026112801\n"],
            'an environment variable' => ["version = '\${HOME}'\n"],
            'a long version' => ["version = '" . str_repeat('1', 300) . "'\n"],
            'a build that is no number' => ["version = '2.0.0'\nbuild = soon\n"],
            'a version with a space' => ["version = '2.0 beta'\n"],
            'text' => ['404: Not Found'],
        ];
    }

    /**
     * Catches: an administrator told to update when they run the newest version, an older one, or a newer one than the project's own (a checkout of dev),
     * or not told when a newer release exists.
     *
     * @dataProvider comparisons
     */
    public function testWhetherTheLatestReleaseIsNewer(string $version, string $build, ?string $latestVersion, ?string $latestBuild, bool $expected): void
    {
        $this->assertSame($expected, ReleaseVersion::isNewer($version, $build, ['version' => (string) $latestVersion, 'build' => $latestBuild]));
    }

    /** @return array<string, array{string, string, ?string, ?string, bool}> */
    public static function comparisons(): array
    {
        return [
            'the same release' => ['1.6.4', '2026022801', '1.6.4', '2026022801', false],
            'a newer build' => ['1.6.4', '2026022801', '1.6.4', '2026030101', true],
            'an older build' => ['1.6.4', '2026030101', '1.6.4', '2026022801', false],
            'the build decides when both have one' => ['2.0.0', '2026112801', '1.9.9', '2026112901', true],
            'a newer version and no build' => ['1.6.4', '2026022801', '1.7.0', null, true],
            'an older version and no build' => ['1.6.4', '2026022801', '1.6.3', null, false],
            'a final release after a beta' => ['2.0.0-beta1', '', '2.0.0', null, true],
            'a beta after the final release' => ['2.0.0', '', '2.0.0-beta1', null, false],
            'an installed build that is no number' => ['1.6.4', 'x', '1.6.5', '2026030101', true],
            'nothing to compare' => ['', '', '', null, false],
        ];
    }
}
