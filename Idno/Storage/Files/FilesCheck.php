<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Exception\Http\RedirectionException;
use AsyncAws\Core\Exception\Http\ServerException;
use AsyncAws\S3\S3Client;
use Idno\Exceptions\TechnicalException;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Whether the object storage the site keeps its files in (`uploadpath = s3://bucket/prefix/`) can be used, and when it cannot, the one reason a
 * maintainer needs: a setting that is wrong, a service that cannot be reached, credentials that are refused, a key that may not do what the site
 * needs, a bucket that is not there, a bucket in another region.
 *
 * The check writes one small object beside the site's folders (`<prefix>/.idno-files-check-<random>`: the name no file of the site has, in no folder),
 * reads it back and deletes it: three requests, no listing. It is made when someone asks (the diagnostics page, the upgrade, the installer), never on an
 * ordinary request.
 *
 * What it says holds no credential and no address of the bucket: `kind` and `step` are fixed words, and `detail` is set only for a wrong setting, whose
 * message names the setting and never its value (`FilesystemFactory`). The service's own error text, which names the bucket, is not kept.
 */
final class FilesCheck
{
    /** The store can be written, read and deleted in. */
    public const OK = 'ok';

    /** A setting is wrong (`detail` says which, by name). */
    public const SETTING = 'setting';

    /** The service cannot be reached: the name does not resolve, the connection is refused or times out, or it answers with a server error. */
    public const UNREACHABLE = 'unreachable';

    /** The service refuses the access key and secret, or there are none and the service wants them. */
    public const CREDENTIALS = 'credentials';

    /** The service accepts the key and refuses what the site needs of it (`step`: write, read or delete). */
    public const PERMISSION = 'permission';

    /** There is no such bucket. */
    public const BUCKET = 'missing';

    /** The bucket is in another region than `aws_region`. */
    public const REGION = 'region';

    /** Something else (the log of the web server has its HTTP status and error code). */
    public const OTHER = 'other';

    /**
     * @param string $kind   One of the result constants: what the check found
     * @param string $step   The step that failed (write, read or delete); empty when none or not known
     * @param string $detail Text from the service or the client about the failure; empty when there is none
     * @param int    $status The HTTP status the service answered; 0 when there was none
     * @param string $code   The error code the service answered, kept only when it is plain letters and digits; empty otherwise
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $step = '',
        public readonly string $detail = '',
        public readonly int $status = 0,
        public readonly string $code = '',
    )
    {
    }

    /**
     * Checks the store the boot settings name (an `s3://` upload path). The client replaces the one built from the settings (tests pass one on a fake service).
     *
     * @param array<string, mixed> $config the boot configuration
     */
    public static function of(array $config, ?S3Client $s3 = null, ?HttpClientInterface $http = null): self
    {
        try {
            $filesystem = FilesystemFactory::fromConfig($config, $s3, $http, null, true);
        } catch (TechnicalException | \LogicException $e) {
            // The message names the setting, never a value
            return new self(self::SETTING, '', $e->getMessage());
        }

        return self::run($filesystem, !empty($config['aws_key']));
    }

    /**
     * Writes, reads and deletes the check object in a filesystem.
     *
     * @param bool $keyGiven whether the settings hold an access key (without one, an answer of "access denied" is a missing credential)
     */
    public static function run(FilesystemOperator $filesystem, bool $keyGiven = true): self
    {
        $path  = '.idno-files-check-' . bin2hex(random_bytes(8));
        $bytes = 'idno ' . bin2hex(random_bytes(8));
        $step  = 'write';
        try {
            $filesystem->write($path, $bytes);
            $step = 'read';
            if ($filesystem->read($path) !== $bytes) {
                self::tryToDelete($filesystem, $path);

                return new self(self::OTHER, 'read');
            }
            $step = 'delete';
            $filesystem->delete($path);
        } catch (FilesystemException $e) {
            if ($step === 'read') {
                self::tryToDelete($filesystem, $path);
            }

            return self::refused($e, $step, $keyGiven);
        }

        return new self(self::OK);
    }

    /**
     * What the log of the server holds about a failure: the reason, the step, the name of the wrong setting, or the HTTP status and the service's error code
     * (a plain word of at most 64 letters and digits; nothing else of the answer, which names the bucket).
     */
    public function forLog(): string
    {
        $answer = $this->status === 0 ? '' : 'HTTP ' . $this->status . ($this->code === '' ? '' : ' ' . $this->code);
        $more   = $this->detail !== '' ? substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $this->detail), 0, 300) : $answer;

        return $this->kind . ($this->step === '' ? '' : ' (' . $this->step . ')') . ($more === '' ? '' : ': ' . $more);
    }

    /**
     * Whether the storage can be used (the check found nothing wrong).
     */
    public function ok(): bool
    {
        return $this->kind === self::OK;
    }

    /**
     * Deletes the test file, ignoring a failure: the check's result does not depend on it.
     */
    private static function tryToDelete(FilesystemOperator $filesystem, string $path): void
    {
        try {
            $filesystem->delete($path);
        } catch (FilesystemException) {
        }
    }

    /**
     * Which reason a failure is: read from the service's answer (the exception of the client that Flysystem wraps), never from its text.
     */
    private static function refused(\Throwable $failure, string $step, bool $keyGiven): self
    {
        for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof HttpException) {
                $status = $e->getResponse()->getStatusCode();
                $code   = (string) $e->getAwsCode();
                $safe   = preg_match('/\A[A-Za-z0-9]{1,64}\z/', $code) === 1 ? $code : '';
                if ($e instanceof RedirectionException || in_array($code, ['PermanentRedirect', 'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException'], true)) {
                    return new self(self::REGION, $step, '', $status, $safe);
                }
                if ($code === 'NoSuchBucket' || ($status === 404 && $step === 'write')) {
                    return new self(self::BUCKET, $step, '', $status, $safe);
                }
                if (in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'ExpiredToken', 'InvalidToken', 'TokenRefreshRequired', 'InvalidSecurity'], true) || $status === 401) {
                    return new self(self::CREDENTIALS, $step, '', $status, $safe);
                }
                if ($status === 403) {
                    return new self($keyGiven ? self::PERMISSION : self::CREDENTIALS, $step, '', $status, $safe);
                }
                if ($e instanceof ServerException) {
                    return new self(self::UNREACHABLE, $step, '', $status, $safe);
                }

                return new self(self::OTHER, $step, '', $status, $safe);
            }
            if ($e instanceof TransportExceptionInterface) {
                return new self(self::UNREACHABLE, $step);
            }
        }

        return new self(self::OTHER, $step);
    }
}
