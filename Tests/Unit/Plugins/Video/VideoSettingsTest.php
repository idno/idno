<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Video;

use IdnoPlugins\Video\Service\VideoSettings;
use PHPUnit\Framework\TestCase;

/** The Video plugin's list of blocked hosts is cleaned into lower-case host names. */
final class VideoSettingsTest extends TestCase
{
    // Catches: an administrator's blocked-hosts list (typed, pasted as addresses, or fixed in configuration as one string) keeping junk, address literals or
    // duplicates, or a mixed-case entry not matching the lower-case host it is meant to block.
    public function testTheBlockedHostsAreHostNamesInLowerCaseEachOnce(): void
    {
        $this->assertSame(
            ['worse.example', 'bad.example', 'tube.example.org'],
            VideoSettings::cleanHosts("https://Worse.Example/x\nbad.example, BAD.example;127.0.0.1 localhost <script> tube.example.org/path?x#y")
        );
        $this->assertSame([], VideoSettings::cleanHosts(['a.example']), 'only text is read');
        $this->assertSame([], VideoSettings::cleanHosts(''));
    }
}
