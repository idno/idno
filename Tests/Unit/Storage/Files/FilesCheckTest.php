<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesCheck;
use PHPUnit\Framework\TestCase;

/**
 * What a maintainer is told about the object storage the site keeps its files in: that it works, or the one reason it does not, with no secret and no
 * address of the bucket in what is said.
 */
final class FilesCheckTest extends TestCase
{
    private const CONFIG = ['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'AKIAEXAMPLEKEY', 'aws_secret' => 'wJalrEXAMPLESECRET'];

    // Catches: an administrator told the files check has failed (or passed) on the strength of a folder test, when the files are in a bucket that works
    public function testABucketTheSiteCanWriteReadAndDeleteInIsReportedAsWorking(): void
    {
        $fake = new FakeS3();

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertTrue($check->ok());
        $this->assertSame(FilesCheck::OK, $check->kind);
        $this->assertSame([], $fake->objects, 'the check leaves nothing in the bucket');
        $this->assertSame(['PUT', 'GET', 'DELETE'], array_column($fake->requests, 'method'), 'three requests, and no listing');
        $this->assertStringStartsWith('up/.idno-files-check-', $fake->requests[0]['key'], 'beside the site\'s folders, under no name a file of the site has');
    }

    // Catches: the check writing where the site's files are, so that a probe shows up in the folder listing the site makes to find its own folder
    public function testTheCheckObjectIsNotInAnyFolderOfTheUploadDirectory(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (string $method, string $key): ?int => $method === 'DELETE' ? 500 : null;

        FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertCount(1, $fake->objects);
        $this->assertStringNotContainsString('/', substr((string) array_key_first($fake->objects), strlen('up/')), 'a single object under the prefix, in no folder');
    }

    // Catches: a missing bucket reported as a general failure, so that the maintainer looks at credentials and the network
    public function testABucketThatDoesNotExistIsNamedAsThatReason(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (): array => [404, 'NoSuchBucket'];

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertFalse($check->ok());
        $this->assertSame(FilesCheck::BUCKET, $check->kind);
    }

    // Catches: refused credentials reported as an unreachable service
    public function testRefusedCredentialsAreNamedAsThatReason(): void
    {
        foreach (['InvalidAccessKeyId', 'SignatureDoesNotMatch'] as $code) {
            $fake = new FakeS3();
            $fake->failWith = fn (): array => [403, $code];

            $this->assertSame(FilesCheck::CREDENTIALS, FilesCheck::of(self::CONFIG, $fake->client())->kind, $code);
        }
    }

    // Catches: a key that is accepted but may not write reported as a wrong key: changing the key does not help, changing what it may do does
    public function testAKeyThatMayNotWriteIsToldApartFromAWrongKey(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (string $method): ?int => $method === 'PUT' ? 403 : null;

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertSame(FilesCheck::PERMISSION, $check->kind);
        $this->assertSame('write', $check->step);
    }

    // Catches: a key that may write but not delete passing the check, and then every deleted post leaving its files in the bucket
    public function testAKeyThatMayNotDeleteIsReportedWithTheStepThatFailed(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (string $method): ?int => $method === 'DELETE' ? 403 : null;

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertSame(FilesCheck::PERMISSION, $check->kind);
        $this->assertSame('delete', $check->step);
    }

    // Catches: a bucket in another region (an answer with a redirect or a "wrong region" error) reported as a missing bucket
    public function testABucketInAnotherRegionIsNamedAsThatReason(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (): array => [400, 'AuthorizationHeaderMalformed'];

        $this->assertSame(FilesCheck::REGION, FilesCheck::of(self::CONFIG, $fake->client())->kind);
    }

    // Catches: a service that cannot be reached (the name does not resolve, the connection is refused) reported as refused credentials
    public function testAServiceThatCannotBeReachedIsNamedAsThatReason(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (): string => 'Connection refused';

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertSame(FilesCheck::UNREACHABLE, $check->kind);
    }

    // Catches: a wrong setting only logged by the factory, so that the files check says nothing of why the site has no files; and the setting's value printed
    public function testAWrongSettingIsReportedByName(): void
    {
        $check = FilesCheck::of(['aws_key' => '', 'aws_endpoint' => ''] + self::CONFIG);

        $this->assertSame(FilesCheck::SETTING, $check->kind);
        $this->assertStringContainsString('aws_key', $check->detail);
        $this->assertStringNotContainsString('wJalrEXAMPLESECRET', $check->detail);
    }

    // Catches: an endpoint the site's rule refuses (plain http to a public address) reported as an outage
    public function testAnEndpointTheRuleRefusesIsReportedAsASettingToChange(): void
    {
        $check = FilesCheck::of(['aws_endpoint' => 'http://8.8.8.8'] + self::CONFIG);

        $this->assertSame(FilesCheck::SETTING, $check->kind);
        $this->assertStringContainsString('aws_endpoint', $check->detail);
    }

    // Catches: a secret, a key or the bucket's address in what the check says, which an administrator pastes to whoever helps with the site
    public function testNothingTheCheckSaysHoldsASecretOrTheBucket(): void
    {
        foreach ([[404, 'NoSuchBucket'], [403, 'InvalidAccessKeyId'], [400, 'AuthorizationHeaderMalformed'], 'Connection refused', 500] as $failure) {
            $fake = new FakeS3();
            $fake->failWith = fn () => $failure;

            $said = json_encode(get_object_vars(FilesCheck::of(self::CONFIG, $fake->client())), JSON_THROW_ON_ERROR);

            foreach (['AKIAEXAMPLEKEY', 'wJalrEXAMPLESECRET', FakeS3::BUCKET, 's3.test'] as $private) {
                $this->assertStringNotContainsString($private, $said);
            }
        }
    }

    // Catches: the Diagnostics page (or the web installer) hanging for minutes on a service that takes connections and never answers, until the web server
    // kills the request before it can say "unreachable"
    public function testAServiceThatNeverAnswersIsReportedUnreachableWithinSeconds(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, (string) $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $config = ['aws_endpoint' => 'http://127.0.0.1:' . $port] + self::CONFIG;

        $started = microtime(true);
        $check  = FilesCheck::of($config);
        $took   = microtime(true) - $started;
        fclose($server);

        $this->assertSame(FilesCheck::UNREACHABLE, $check->kind);
        $this->assertSame('write', $check->step, 'the first request fails and nothing else is tried');
        $this->assertLessThan(10.0, $took, 'one request is given a few seconds, with no retry');
    }

    // Catches: a failure of kind "other" that leaves the maintainer nothing to go on in the log: the HTTP status and the service's error code are kept (and
    // only those: the service's own text names the bucket)
    public function testTheStatusAndErrorCodeOfAnUnknownAnswerAreKeptForTheLog(): void
    {
        $fake = new FakeS3();
        $fake->failWith = fn (): array => [409, 'OperationAborted'];

        $check = FilesCheck::of(self::CONFIG, $fake->client());

        $this->assertSame(FilesCheck::OTHER, $check->kind);
        $this->assertSame('other (write): HTTP 409 OperationAborted', $check->forLog());
    }

    // Catches: an error code from a hostile or odd service (markup, control characters, a very long text) reaching the log
    public function testAnErrorCodeThatIsNotAPlainWordIsNotKept(): void
    {
        foreach (["Bad\nCode", str_repeat('A', 65), 'a b', '<x>'] as $code) {
            $fake = new FakeS3();
            $fake->failWith = fn (): array => [409, $code];

            $this->assertSame('other (write): HTTP 409', FilesCheck::of(self::CONFIG, $fake->client())->forLog(), $code);
        }
    }
}
