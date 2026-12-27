<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin's container listeners (`#[AsEventListener]` on a class under its `Service/`) hear the site's events only while the plugin is
 * enabled.
 */
final class PluginListenerGateTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    public const PLUGIN = 'FixtureListener';

    /** Points the site at the folder that holds the external fixture plugin. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Adds an administrator. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->addUser('owner', admin: true);
    }

    /** Removes the external plugin folder after the site is stopped. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /**
     * The plugin's one service: a listener of `saved` that appends the event's name and the PHP SAPI that ran it to the file `marks` in the
     * plugin's folder.
     *
     * @return array<string, string> The plugin's files: path inside the plugin folder, and the file's content.
     */
    public static function markerFiles(): array
    {
        return ['Service/Marker.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureListener\Service;

            use Idno\Core\Event;
            use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

            final class Marker
            {
                #[AsEventListener(event: 'saved')]
                public function mark(Event $event, string $name): void
                {
                    file_put_contents(dirname(__DIR__) . '/marks', $name . ' ' . PHP_SAPI . "\n", FILE_APPEND | LOCK_EX);
                }
            }
            PHP];
    }

    /**
     * A listener of `user/auth/request`, which the legacy application triggers while it boots: it authenticates a request that names a member
     * in the header `X-Fixture-User`, the way a plugin that signs people in with a token does.
     */
    private const HEADER_AUTH = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace IdnoPlugins\FixtureListener\Service;

        use Idno\Core\Event;
        use Idno\Entities\User;
        use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

        final class HeaderAuth
        {
            #[AsEventListener(event: 'user/auth/request')]
            public function authenticate(Event $event): void
            {
                $handle = (string) ($_SERVER['HTTP_X_FIXTURE_USER'] ?? '');
                $user = $handle === '' ? null : User::getByHandle($handle);
                if ($user instanceof User) {
                    $event->setResponse($user);
                }
            }
        }
        PHP;

    /** The text the fixture plugin's listener has written to its `marks` file so far (empty when it wrote none). */
    private function marks(): string
    {
        $file = $this->externalPluginPath() . '/IdnoPlugins/' . self::PLUGIN . '/marks';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** Saves a new entity, which triggers `saved`. */
    private function saveSomething(): void
    {
        $this->assertTrue($this->runInSite('$item = new \Idno\Entities\GenericDataItem(); $item->setDatatype("fixture/mark"); return $item->save(true) !== false;'));
    }

    /** Catches: a plugin the administrator switched off still acting on every post saved (sending it somewhere they turned off). */
    public function testADisabledPluginsListenerIsNotCalled(): void
    {
        $this->writePlugin(self::PLUGIN, self::markerFiles());

        $this->saveSomething();

        $this->assertSame('', $this->marks());
    }

    /** Catches: an enabled plugin's container listener never hearing the legacy events it listens to. */
    public function testAnEnabledPluginsListenerIsCalled(): void
    {
        $this->writePlugin(self::PLUGIN, self::markerFiles());
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(self::PLUGIN) . ');'));

        $this->saveSomething();

        $this->assertSame("saved cli\n", $this->marks());
    }

    /** Catches: an enabled plugin's listener of an event the site triggers while it starts (signing a request in) never being called. */
    public function testAnEnabledPluginsListenerHearsTheEventsOfTheBoot(): void
    {
        $this->writePlugin(self::PLUGIN, ['Service/HeaderAuth.php' => self::HEADER_AUTH]);
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(self::PLUGIN) . ');'));

        $response = $this->site()->request('GET', '_test/whoami', ['X-Fixture-User' => 'owner']);

        $this->assertSame(200, $response->status, $this->serverLog());
        $this->assertSame('owner', $response->json()['handle']);
    }
}
