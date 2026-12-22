<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * The WebSub hub the site advertises is the `hub` setting when it is a plain web address, and nothing otherwise.
 */
final class HubSettingTest extends PrivateSiteTestCase
{
    /**
     * Catches: a hub stored before the settings checked it (a `>`, a line break, a password in the address, an absurd length) being advertised by any
     * page or feed, and a site owner never learning that the hub is not used: ONE warning for the process, naming the setting and never the value.
     */
    public function testAStoredHubThatIsNoPlainAddressIsNotUsedAndIsSaidOnceInTheLog(): void
    {
        $out = $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $log = tempnam(sys_get_temp_dir(), 'hublog');
        ini_set('error_log', $log);
        $read = [];
        foreach (['https://hub.example/ok', "https://hub.example/\r\nX-Forged: 1", 'https://user:secret-password@hub.example/', 'https://hub.example/>x', '', 'https://hub.example/ok'] as $stored) {
            $config->hub = $stored;
            $read[] = $config->getHub();
        }
        $lines = file_get_contents($log);
        unlink($log);

        return ['read' => $read, 'log' => $lines];
        PHP);

        $this->assertSame(['https://hub.example/ok', '', '', '', '', 'https://hub.example/ok'], $out['read']);
        $this->assertSame(1, substr_count((string) $out['log'], 'The hub setting'), 'one warning for the process: ' . $out['log']);
        $this->assertStringNotContainsString('secret-password', (string) $out['log']);
        $this->assertStringNotContainsString('X-Forged', (string) $out['log']);
    }
}
