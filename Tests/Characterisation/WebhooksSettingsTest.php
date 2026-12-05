<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The webhooks settings page over HTTP, on a site of the test's own.
 */
final class WebhooksSettingsTest extends PrivateSiteTestCase
{
    use LogsIn;

    /**
     * A hand-made request cannot store an address that is not a web address. Catches: `javascript:`, `ftp:` and `//host` addresses becoming hooks
     * the site tries to post to.
     */
    public function testAnAddressThatIsNotAWebAddressIsRefusedOnSave(): void
    {
        $admin = $this->registerUser('ada');
        $settings = $this->site()->request('GET', '/account/settings/', ['Cookie' => $admin]);
        $enabled = $this->site()->request('POST', '/admin/plugins/', ['Cookie' => $admin], ['__bTk' => self::formToken($settings->body, '/account/settings/')['__bTk'] ?? '', 'plugin' => 'Webhooks', 'plugin_action' => 'install']);
        $this->assertTrue($enabled->json()['status'] ?? false, 'the plugin is enabled');
        $this->assertSame(200, $this->site()->request('GET', '/admin/webhooks/', ['Cookie' => $admin])->status);
        $answer = $this->site()->request('POST', '/admin/webhooks/', ['Cookie' => $admin], ['__bTk' => self::formToken($settings->body, '/account/settings/')['__bTk'] ?? ''] + [
            'webhooks' => ['javascript:alert(1)', 'ftp://hooks.example/a', '//hooks.example/b', 'https://hooks.example/ok'],
            'titles' => ['', '', '', 'Fine'],
        ]);
        $this->assertSame(302, $answer->status);

        $stored = $this->runInSite('return \Idno\Core\Idno::site()->config()->webhook_syndication;');
        $this->assertSame([['url' => 'https://hooks.example/ok', 'title' => 'Fine']], $stored);
    }
}
