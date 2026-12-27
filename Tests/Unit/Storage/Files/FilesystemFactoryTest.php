<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use AsyncAws\S3\S3Client;
use Idno\Config\LegacyConfigLoader;
use Idno\Exceptions\TechnicalException;
use Idno\Storage\Files\FileStore;
use Idno\Storage\Files\FilesystemFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** What the filesystem factory builds from the site's configuration: the local store, the S3 store, and the endpoint and timeout settings that reach the client. */
final class FilesystemFactoryTest extends TestCase
{
    private const ID = 'abcd0123456789abcdef0123456789ab';

    private ?string $tmp = null;

    /** Removes the temporary directory a test made, if any. */
    protected function tearDown(): void
    {
        if ($this->tmp !== null && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->tmp);
        }
    }

    /**
     * Opens a memory stream holding the bytes, rewound to the start.
     *
     * @return resource The readable stream.
     */
    private function stream(string $bytes)
    {
        $s = fopen('php://memory', 'w+');
        fwrite($s, $bytes);
        rewind($s);

        return $s;
    }

    /**
     * Loads the site's configuration from environment variables alone, as a site with no config file would.
     *
     * @param array<string, string> $env The environment variables to read the configuration from.
     * @return array<string, mixed> The configuration the loader makes from them.
     */
    private function configFor(array $env): array
    {
        return (new LegacyConfigLoader())->load('/nonexistent-idno-project', [], $env)->all();
    }

    /**
     * A store over an S3 client that is given a mock HTTP client, so the requests it would make can be read.
     *
     * @param array<string, mixed> $config The configuration to build the filesystem from.
     * @return array{0: \ArrayObject<int, array{method: string, url: string}>, 1: FileStore} The requests the mock client received (filled as the store is used), and the store.
     */
    private function s3Store(array $config): array
    {
        $requests = new \ArrayObject();
        $http     = new MockHttpClient(function (string $method, string $url) use ($requests) {
            $requests[] = ['method' => $method, 'url' => $url];

            return new MockResponse('', ['http_code' => 200]);
        });
        $s3 = new S3Client(['region' => $config['aws_region'] ?? 'us-east-1', 'accessKeyId' => 'k', 'accessKeySecret' => 's'], null, $http);
        $store = new FileStore(FilesystemFactory::fromConfig($config, $s3), 'example.com');

        return [$requests, $store];
    }

    public function testALocalUploadPathIsTheLocalAdapter(): void
    {
        $this->tmp = sys_get_temp_dir() . '/idno-fsfactory-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
        $config = ['uploadpath' => $this->tmp . '/'];

        $this->assertFalse(FilesystemFactory::isS3($config));
        $store = new FileStore(FilesystemFactory::fromConfig($config), 'example.com');
        $store->storeAs(self::ID, $this->stream('hi'), ['a' => 1]);

        $file = $this->tmp . '/example.com/a/b/c/d/' . self::ID . '.file';
        $this->assertSame('hi', file_get_contents($file));
        $this->assertSame('{"a":1}', file_get_contents($this->tmp . '/example.com/a/b/c/d/' . self::ID . '.data'));
    }

    public function testTheS3VariablesSelectTheS3Adapter(): void
    {
        $config = $this->configFor([
            'IDNO_AWS_S3_BUCKET'            => 'b',
            'IDNO_AWS_S3_PATH_PREFIX'       => 'up',
            'IDNO_AWS_S3_REGION'            => 'eu-west-1',
            'IDNO_AWS_S3_ACCESS_KEY_ID'     => 'key',
            'IDNO_AWS_S3_SECRET_ACCESS_KEY' => 'secret',
        ]);
        $this->assertTrue(FilesystemFactory::isS3($config));

        [$requests, $store] = $this->s3Store($config);
        $store->storeAs(self::ID, $this->stream('hi'), ['a' => 1]);

        $puts = array_values(array_filter($requests->getArrayCopy(), fn (array $r) => $r['method'] === 'PUT'));
        $this->assertNotEmpty($puts);
        $url = $puts[0]['url'];
        $this->assertStringContainsString('eu-west-1', $url);
        $this->assertStringContainsString('/up/example.com/a/b/c/d/' . self::ID . '.file', $url);
        $this->assertMatchesRegularExpression('#//(b\.s3\.|s3\.[^/]*/b/)#', $url);
    }

    public function testCloudcubeSelectsTheS3Adapter(): void
    {
        $config = $this->configFor([
            'CLOUDCUBE_URL'               => 'https://cloud-cube-eu.s3.amazonaws.com/abc',
            'CLOUDCUBE_ACCESS_KEY_ID'     => 'key',
            'CLOUDCUBE_SECRET_ACCESS_KEY' => 'secret',
        ]);
        $this->assertTrue(FilesystemFactory::isS3($config));
        $this->assertSame('eu-west-1', $config['aws_region']);

        [$requests, $store] = $this->s3Store($config);
        $store->storeAs(self::ID, $this->stream('hi'), []);

        $puts = array_values(array_filter($requests->getArrayCopy(), fn (array $r) => $r['method'] === 'PUT'));
        $this->assertNotEmpty($puts);
        $this->assertStringContainsString('cloud-cube-eu', $puts[0]['url']);
        $this->assertStringContainsString('/abc/example.com/a/b/c/d/' . self::ID . '.file', $puts[0]['url']);
    }

    public function testNoUploadPathThrows(): void
    {
        $this->expectException(\LogicException::class);
        FilesystemFactory::fromConfig([]);
    }

    public function testAnEmptyUploadPathThrows(): void
    {
        $this->expectException(\LogicException::class);
        FilesystemFactory::fromConfig(['uploadpath' => '/']);
    }

    public function testTheS3VariablesMapToTheClientOptions(): void
    {
        $config = $this->configFor([
            'IDNO_AWS_S3_BUCKET'            => 'b',
            'IDNO_AWS_S3_REGION'            => 'eu-west-1',
            'IDNO_AWS_S3_ACCESS_KEY_ID'     => 'key',
            'IDNO_AWS_S3_SECRET_ACCESS_KEY' => 'secret',
        ]);
        $this->assertSame(
            ['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'],
            FilesystemFactory::s3Options($config)
        );
    }

    public function testCloudcubeMapsToTheClientOptions(): void
    {
        $config = $this->configFor([
            'CLOUDCUBE_URL'               => 'https://cloud-cube-eu.s3.amazonaws.com/abc',
            'CLOUDCUBE_ACCESS_KEY_ID'     => 'ck',
            'CLOUDCUBE_SECRET_ACCESS_KEY' => 'cs',
        ]);
        $this->assertSame(
            ['region' => 'eu-west-1', 'accessKeyId' => 'ck', 'accessKeySecret' => 'cs'],
            FilesystemFactory::s3Options($config)
        );
    }

    public function testNoCredentialsInTheConfigLeavesTheSdkDefaultChain(): void
    {
        $config = $this->configFor(['IDNO_AWS_S3_BUCKET' => 'b', 'IDNO_AWS_S3_REGION' => 'eu-west-1']);
        $this->assertSame(['region' => 'eu-west-1'], FilesystemFactory::s3Options($config));
    }

    /**
     * A store built by the factory itself (so that the client it makes is the one under test) on a mock HTTP client.
     *
     * @param array<string, mixed> $config The configuration to build the filesystem from.
     * @return array{0: \ArrayObject<int, array{method: string, url: string, options: array<string, mixed>}>, 1: FileStore, 2: \League\Flysystem\FilesystemOperator} The requests the mock
     *         client received (filled as the store is used), the store, and the filesystem under it.
     */
    private function factoryStore(array $config): array
    {
        $requests = new \ArrayObject();
        $base     = new MockHttpClient(function (string $method, string $url, array $options) use ($requests) {
            $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('', ['http_code' => 200]);
        });
        $filesystem = FilesystemFactory::fromConfig($config, null, $base);

        return [$requests, new FileStore($filesystem, 'example.com'), $filesystem];
    }

    /**
     * The configuration of an S3 store at `s3://bkt/up/`, with the given settings added or replaced.
     *
     * @return array<string, mixed> The configuration.
     */
    private function s3Config(array $extra = []): array
    {
        return $extra + ['uploadpath' => 's3://bkt/up/', 'aws_region' => 'us-east-1', 'aws_key' => 'k', 'aws_secret' => 'sekrit-value'];
    }

    public function testAnEndpointAndPathStyleReachTheClient(): void
    {
        [$requests, $store] = $this->factoryStore($this->s3Config(['aws_endpoint' => 'https://objects.example.net', 'aws_path_style' => '1']));
        $store->storeAs(self::ID, $this->stream('hi'), []);
        $this->assertStringStartsWith('https://objects.example.net/bkt/up/example.com/a/b/c/d/' . self::ID . '.file', $requests[0]['url']);

        [$requests, $store] = $this->factoryStore($this->s3Config(['aws_endpoint' => 'https://objects.example.net']));
        $store->storeAs(self::ID, $this->stream('hi'), []);
        $this->assertStringStartsWith('https://bkt.objects.example.net/up/', $requests[0]['url']);
    }

    // Catches: a store that cannot be reached holding a PHP worker for minutes per file (a page with ten pictures taking the site down): the connection is
    // given a few seconds, and a read that could not reach the service is not tried again (the retry of the service's own busy answers stays)
    public function testAReadThatCannotReachTheServiceFailsAfterOneShortAttempt(): void
    {
        $attempts = new \ArrayObject();
        $base     = new MockHttpClient(function (string $method, string $url, array $options) use ($attempts) {
            $attempts[] = $options['max_connect_duration'] ?? 0;

            return new MockResponse([], ['error' => 'Connection timed out']);
        });
        $filesystem = FilesystemFactory::fromConfig($this->s3Config(), null, $base);

        try {
            $filesystem->fileExists('example.com/a/b/c/d/' . self::ID . '.file');
            $this->fail('an unreachable service is an error, never "not found"');
        } catch (\Throwable) {
            $this->addToAssertionCount(1);
        }

        $this->assertCount(1, $attempts, 'no second try of a read');
        $this->assertGreaterThan(0, $attempts[0], 'the connection has a bound');
        $this->assertLessThanOrEqual(5, $attempts[0], 'a few seconds');
    }

    // Catches: a long upload or a move being cut off by the connect bound: the request's total time stays unlimited, only the idle timeout applies once connected
    public function testTheConnectBoundDoesNotLimitALongTransfer(): void
    {
        $options = \Idno\Http\Client\HttpClientFactory::storageOptions([]);

        $this->assertSame(0, $options['max_duration']);
        $this->assertGreaterThanOrEqual(60.0, $options['timeout']);
    }

    public function testTheSitesProxyAndCertificateSettingsReachTheClient(): void
    {
        [$requests, $store] = $this->factoryStore($this->s3Config([
            'proxy_string' => 'proxyuser:proxypass@proxy.internal:3128', 'disable_ssl_verify' => '1',
        ]));
        $store->storeAs(self::ID, $this->stream('hi'), []);
        $options = $requests[0]['options'];
        $this->assertSame('http://proxyuser:proxypass@proxy.internal:3128', $options['proxy']);
        $this->assertFalse($options['verify_peer']);
        $this->assertFalse($options['verify_host']);

        [$requests, $store] = $this->factoryStore($this->s3Config());
        $store->storeAs(self::ID, $this->stream('hi'), []);
        $this->assertNull($requests[0]['options']['proxy'] ?? null);
        $this->assertTrue($requests[0]['options']['verify_peer']);
    }

    public function testALargeUploadIsNotCutOffByTheSitesRequestTimeLimit(): void
    {
        [$requests, $store] = $this->factoryStore($this->s3Config());
        $store->storeAs(self::ID, $this->stream('hi'), []);
        $this->assertEquals(0, $requests[0]['options']['max_duration']);
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function endpoints(): iterable
    {
        yield 'https on a public host' => ['https://objects.example.net', true];
        yield 'https with a port' => ['https://objects.example.net:9000', true];
        yield 'http on loopback' => ['http://127.0.0.1:9000', true];
        yield 'http on localhost' => ['http://localhost:9000', true];
        yield 'http on IPv6 loopback' => ['http://[::1]:9000', true];
        yield 'http on a private address' => ['http://10.1.2.3:9000', true];
        yield 'http on a public address' => ['http://203.0.113.9:9000', false];
        yield 'a user name and password in the address' => ['https://user:topsecret@objects.example.net', false];
        yield 'a path' => ['https://objects.example.net/bucket', false];
        yield 'a query' => ['https://objects.example.net/?a=b', false];
        yield 'another scheme' => ['ftp://objects.example.net', false];
        yield 'no scheme' => ['objects.example.net', false];
        yield 'text that is no address' => ['not a url', false];
    }

    /**
     * A plain http endpoint is refused unless it is a local test address; other endpoints are accepted or refused as the case says.
     *
     * @dataProvider endpoints
     */
    public function testAPlainHttpEndpointIsRefusedUnlessItIsALocalTestAddress(string $endpoint, bool $accepted): void
    {
        $config = $this->s3Config(['aws_endpoint' => $endpoint]);
        if ($accepted) {
            $this->assertNotEmpty(FilesystemFactory::s3Options($config)['endpoint']);

            return;
        }
        try {
            FilesystemFactory::s3Options($config);
            $this->fail('The endpoint should have been refused.');
        } catch (TechnicalException $e) {
            $this->assertStringContainsString('aws_endpoint', $e->getMessage());
            $this->assertStringNotContainsString('topsecret', $e->getMessage());
        }
    }

    public function testAnUploadPathNamingABucketWithoutCredentialsSaysWhatIsMissing(): void
    {
        // A custom service has no instance role to fall back on.
        try {
            FilesystemFactory::s3Options(['uploadpath' => 's3://b/', 'aws_endpoint' => 'https://objects.example.net']);
            $this->fail('An endpoint without credentials should have been refused.');
        } catch (TechnicalException $e) {
            $this->assertStringContainsString('aws_key', $e->getMessage());
            $this->assertStringContainsString('aws_secret', $e->getMessage());
        }

        // Half a key is a mistake, not a request for the default chain; the message names the missing half and never the one given.
        try {
            FilesystemFactory::s3Options(['uploadpath' => 's3://b/', 'aws_secret' => 'sekrit-value']);
            $this->fail('A secret without a key should have been refused.');
        } catch (TechnicalException $e) {
            $this->assertStringContainsString('aws_key', $e->getMessage());
            $this->assertStringNotContainsString('sekrit-value', $e->getMessage());
        }
    }

    public function testAnUploadWorksOnABucketThatRefusesAclsBecauseNoAclIsSentByDefault(): void
    {
        [$requests, $store] = $this->factoryStore($this->s3Config());
        $store->storeAs(self::ID, $this->stream('hi'), ['a' => 1]);

        $this->assertCount(2, $requests);
        foreach ($requests as $request) {
            $this->assertSame([], preg_grep('/^x-amz-acl:/i', $request['options']['headers']));
        }
    }

    public function testTheOldPrivateAclCanBeTurnedOn(): void
    {
        [$requests, $store] = $this->factoryStore($this->s3Config(['aws_acl' => 'private']));
        $store->storeAs(self::ID, $this->stream('hi'), []);

        $this->assertNotEmpty(preg_grep('/^x-amz-acl:\s*private$/i', $requests[0]['options']['headers']));
    }

    public function testAPublicAclCannotBeConfigured(): void
    {
        $this->expectException(TechnicalException::class);
        FilesystemFactory::s3Options($this->s3Config(['aws_acl' => 'public-read']));
    }

    public function testChangingVisibilityOnABucketWithoutAclsNeitherThrowsNorAsksTheService(): void
    {
        [$requests, , $filesystem] = $this->factoryStore($this->s3Config());
        $filesystem->setVisibility('x/y.file', 'private');

        $this->assertSame('private', $filesystem->visibility('x/y.file'));
        $this->assertCount(0, $requests);
    }

    public function testCredentialsFoundByTheDefaultLookupDoNotGoThroughTheSitesProxy(): void
    {
        // An AWS site with an instance role behind a proxy: the role's address is link-local and the proxy cannot reach it.
        $lookups = new \ArrayObject();
        $lookup  = new MockHttpClient(function (string $method, string $url, array $options) use ($lookups) {
            $lookups[] = $options;

            return new MockResponse('', ['http_code' => 404]);
        });
        $site = new MockHttpClient(new MockResponse('', ['http_code' => 200]));
        $config = ['uploadpath' => 's3://bkt/up/', 'aws_region' => 'us-east-1', 'proxy_string' => 'proxy.internal:3128', 'disable_ssl_verify' => '1'];

        $filesystem = FilesystemFactory::fromConfig($config, null, $site, $lookup);
        try {
            (new FileStore($filesystem, 'example.com'))->storeAs(self::ID, $this->stream('hi'), []);
        } catch (\Throwable) {
            // No role answers in the test.
        }

        $this->assertNotEmpty($lookups->getArrayCopy());
        foreach ($lookups as $options) {
            $this->assertNull($options['proxy'] ?? null);
            $this->assertNotFalse($options['verify_peer'] ?? true);
        }
    }

    public function testAHostNameThatDoesNotResolveIsNotReportedAsAPublicAddress(): void
    {
        try {
            FilesystemFactory::s3Options($this->s3Config(['aws_endpoint' => 'http://no-such-host.invalid:9000']));
            $this->fail('The endpoint should have been refused.');
        } catch (TechnicalException $e) {
            $this->assertStringContainsString('aws_endpoint', $e->getMessage(), 'the setting to change is named');
            $this->assertStringNotContainsString('no-such-host', $e->getMessage());
        }
    }
}
