<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use AsyncAws\S3\S3Client;
use AsyncAws\Core\AwsError\XmlAwsErrorFactory;
use AsyncAws\Core\Credentials\CacheProvider;
use AsyncAws\Core\Credentials\ChainProvider;
use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use Idno\Exceptions\TechnicalException;
use Idno\Http\Client\HttpClientFactory;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the Flysystem filesystem that holds uploads from the boot configuration (`BootConfig::all()`):
 * an `uploadpath` of `s3://<bucket>/<prefix>/` is S3 (or an S3-compatible service: `aws_endpoint`), any
 * other non-empty one a local directory. The settings of the S3 client are boot settings only, never
 * stored ones: `aws_region`, `aws_key`, `aws_secret`, `aws_endpoint`, `aws_path_style`, `aws_acl`.
 */
final class FilesystemFactory
{
    /**
     * The answers the site's own client tries again (the service's busy answers, as AwsRetryStrategy's default), and a request that could not reach the
     * service only when it writes: a read made while a visitor waits fails at once, so that a store that is down is a quick 503 and not a worker held
     * for every file on the page.
     */
    private const RETRY_STATUS_CODES = [0 => ['PUT', 'POST', 'DELETE'], 423, 425, 429, 500, 502, 503, 504, 507, 510];

    /**
     * Builds the file store the configuration names: S3 when the upload path starts with `s3://`, else a local directory.
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings
     * @param S3Client|null        $s3     replaces the client built from the configuration (tests pass one on a mock HTTP client)
     * @param HttpClientInterface|null $http the client the site's outbound settings are applied to, for the S3 client (null: the default client; tests pass a mock)
     * @param HttpClientInterface|null $credentialsHttp the client the SDK's default credential lookup (instance or container role) uses when no key pair is set (null: a plain client; tests pass a mock)
     * @param bool $quick a client for a check that someone waits for: a few seconds for a request and no retry (the site's own client waits a minute and retries)
     * @throws \LogicException when there is no upload path
     * @throws TechnicalException when the S3 settings are wrong (an endpoint that is not allowed, half a credential, an ACL that is not allowed)
     */
    public static function fromConfig(array $config, ?S3Client $s3 = null, ?HttpClientInterface $http = null, ?HttpClientInterface $credentialsHttp = null, bool $quick = false): FilesystemOperator
    {
        $uploadPath = self::uploadPath($config);
        if (trim($uploadPath, ' /') === '') {
            throw new \LogicException('No upload path is configured.');
        }

        if (self::isS3($config)) {
            $location = substr(trim($uploadPath), strlen('s3://'));
            $slash    = strpos($location, '/');
            $bucket   = $slash === false ? $location : substr($location, 0, $slash);
            $prefix   = $slash === false ? '' : trim(substr($location, $slash), '/');
            if ($bucket === '') {
                throw new \LogicException('The S3 upload path names no bucket.');
            }

            $client = $s3 ?? self::s3Client($config, $http, $credentialsHttp, $quick);

            return new S3Filesystem(self::sendsAcl($config) ? new AsyncAwsS3Adapter($client, $bucket, $prefix) : new NoAclS3Adapter($client, $bucket, $prefix), $client, $bucket, $prefix);
        }

        $visibility = PortableVisibilityConverter::fromArray([
            'file' => ['public' => 0644, 'private' => 0600],
            'dir'  => ['public' => 0755, 'private' => 0700],
        ], Visibility::PUBLIC);

        // The upload directory is created when something is first written to it, not when the adapter is
        // built: a root that cannot be made is then a failure of that write (a FilesystemException the
        // callers handle), never an exception from building the service.
        return new Filesystem(new LocalFilesystemAdapter(rtrim(trim($uploadPath), '/'), $visibility, lazyRootCreation: true));
    }

    /**
     * Whether the upload path names an S3 bucket (it starts with `s3://`).
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings
     */
    public static function isS3(array $config): bool
    {
        return str_starts_with(trim(self::uploadPath($config)), 's3://');
    }

    /**
     * The configured upload path, or an empty string when it is not set or not text.
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings
     */
    private static function uploadPath(array $config): string
    {
        $path = $config['uploadpath'] ?? '';

        return is_string($path) ? $path : '';
    }

    /**
     * The AsyncAws S3 configuration the boot configuration gives: the region; the access key, when the
     * configuration holds both halves (with neither, the SDK's default credential chain applies, which on
     * AWS itself finds the server's role: a custom endpoint has none, so it needs the key); `aws_endpoint`
     * (see endpoint()); and `aws_path_style` (the bucket in the path, `https://host/bucket/key`, instead of
     * in the host name: needed by services reached by an address with no wildcard name, such as a local one).
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings
     * @return array<string, mixed> The options of the AsyncAws S3 client (`region`, `accessKeyId`, `accessKeySecret`, `endpoint`, `pathStyleEndpoint`), only those that are set
     * @throws TechnicalException when the settings are wrong; the message names the setting, never a value
     */
    public static function s3Options(array $config): array
    {
        $options  = [];
        $key      = !empty($config['aws_key']);
        $secret   = !empty($config['aws_secret']);
        $endpoint = self::endpoint($config);

        if ($key !== $secret) {
            throw new TechnicalException('The S3 settings are incomplete: ' . ($key ? 'aws_secret' : 'aws_key') . ' is missing (aws_key and aws_secret are set together, or both left to the server\'s own credentials).');
        }
        if ($endpoint !== null && !$key) {
            throw new TechnicalException('The S3 settings are incomplete: aws_endpoint is set, so aws_key and aws_secret are needed (only AWS itself has credentials of its own to fall back on).');
        }
        self::sendsAcl($config); // a wrong aws_acl is refused here, with the rest

        if (!empty($config['aws_region'])) {
            $options['region'] = (string) $config['aws_region'];
        }
        if ($key) {
            $options['accessKeyId']     = (string) $config['aws_key'];
            $options['accessKeySecret'] = (string) $config['aws_secret'];
        }
        if ($endpoint !== null) {
            $options['endpoint'] = $endpoint;
        }
        $pathStyle = $config['aws_path_style'] ?? '';
        if (!empty($pathStyle) && !(is_string($pathStyle) && in_array(strtolower(trim($pathStyle)), ['false', 'off', 'no', 'none', '0'], true))) {
            $options['pathStyleEndpoint'] = true;
        }

        return $options;
    }

    /**
     * Whether the client sends `ACL: private` with every write (`aws_acl = private`). The default is that it
     * sends none: a bucket with ACLs disabled, which is what AWS gives a new bucket, refuses the header, and
     * other S3-compatible services accept a write without it. Nothing is lost: an object with no ACL is the
     * bucket's own, and the site never serves from the bucket, only through its file page, which checks who
     * may read the file. The only other value is `private`, the earlier behaviour; a public ACL is not one.
     * `none` is the word for the default, and an empty value is it too (config.ini reads `none` as empty).
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings; `aws_acl` is read
     * @throws TechnicalException for any other value
     */
    public static function sendsAcl(array $config): bool
    {
        $acl = $config['aws_acl'] ?? '';
        $acl = is_string($acl) ? strtolower(trim($acl)) : '';

        return match ($acl) {
            '', 'none' => false,
            'private' => true,
            default => throw new TechnicalException('The setting aws_acl must be "none" or "private".'),
        };
    }

    /**
     * The service address `aws_endpoint` names, or null for AWS itself: `https://host[:port]`, with no
     * user name or password, path, query or fragment (the SDK builds those); or `http://host[:port]` only when
     * the host is `localhost`, a loopback or private IP address, or a name that resolves to nothing else: a
     * service on the same machine or network, for tests and local setups, never one across the Internet.
     * The address is the administrator's, from the boot configuration: nothing a request supplies reaches it.
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings; `aws_endpoint` is read
     * @throws TechnicalException
     */
    private static function endpoint(array $config): ?string
    {
        $endpoint = $config['aws_endpoint'] ?? null;
        if ($endpoint === null || $endpoint === '') {
            return null;
        }
        $parts = is_string($endpoint) ? parse_url(trim($endpoint)) : false;
        $host  = is_array($parts) && isset($parts['host']) ? trim(strtolower($parts['host']), '[]') : '';
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $path   = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if (
            !is_array($parts) || $host === '' || !in_array($scheme, ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || trim($path, '/') !== ''
        ) {
            throw new TechnicalException('The setting aws_endpoint must be an https address of the form https://host or https://host:port (no user name, password or path).');
        }
        if ($scheme === 'http' && ($local = self::isLocalHost($host)) !== true) {
            if ($local === null) {
                throw new TechnicalException('The host name in aws_endpoint could not be resolved, so it cannot be checked to be a local address: check the name server, or use the address itself.');
            }
            throw new TechnicalException('The setting aws_endpoint may be plain http only for localhost or a loopback or private address: use https.');
        }

        $url = $scheme . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host);

        return isset($parts['port']) ? $url . ':' . $parts['port'] : $url;
    }

    /**
     * Whether the host is `localhost` or only has loopback or private addresses.
     *
     * @return bool|null null when the name could not be resolved
     */
    private static function isLocalHost(string $host): ?bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        if ($addresses === []) {
            return null;
        }
        foreach ($addresses as $address) {
            // False for a private range (10/8, 172.16/12, 192.168/16, fc00::/7) and a reserved one (loopback, 169.254/16, ...).
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * The S3 client. Its HTTP client has the site's outbound settings (proxy, with its credentials, and
     * certificate verification: HttpClientFactory::storageOptions()) and the SDK's own retry of the answers
     * a service gives when it is busy. It is not the remote client: the address is the administrator's.
     *
     * @param array<string, mixed> $config The boot configuration: `uploadpath` and the `aws_*` settings
     */
    private static function s3Client(array $config, ?HttpClientInterface $base = null, ?HttpClientInterface $credentialsHttp = null, bool $quick = false): S3Client
    {
        $options = self::s3Options($config);
        $http    = HttpClientFactory::createForStorage($config, $base);
        $http    = $quick
            ? $http->withOptions(['timeout' => 3.0, 'max_duration' => 4.0])
            : new RetryableHttpClient(
                $http,
                new AwsRetryStrategy(self::RETRY_STATUS_CODES, 1000, 2.0, 0, 0.1, new XmlAwsErrorFactory()),
                3
            );

        // With no key pair the SDK finds its credentials (a role of the server) with the client it is given, which
        // is the site's: through its proxy, which cannot reach the role's link-local address. The lookup gets a plain client.
        $credentials = isset($options['accessKeyId']) ? null : new CacheProvider(ChainProvider::createDefaultChain($credentialsHttp ?? HttpClient::create()));

        return self::sendsAcl($config) ? new S3Client($options, $credentials, $http) : new NoAclS3Client($options, $credentials, $http);
    }
}
