<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Idno\Core\Upload;
use PHPUnit\Framework\TestCase;

/** How the site tells a form POST whose body PHP dropped for being over the limit, and how it reads and writes sizes such as `8M`. */
final class UploadDroppedTest extends TestCase
{
    private const FORM = 'multipart/form-data; boundary=x';

    // A big upload answered "Invalid token." instead of "too large": the body PHP drops is a form POST over the limit with nothing parsed
    public function testAFormPostOverTheLimitWithNothingParsedWasDropped(): void
    {
        $this->assertTrue(Upload::wasDropped('POST', false, self::FORM, '9000', 8000));
        $this->assertTrue(Upload::wasDropped('POST', false, 'application/x-www-form-urlencoded', 9000, 8000));
    }

    // A form that was read, a body of exactly the limit, a limit of none, a JSON body, a GET and a chunked request (no length) are not dropped
    public function testWhatPhpDidNotDropIsNotReported(): void
    {
        $this->assertFalse(Upload::wasDropped('POST', true, self::FORM, 9000, 8000), 'fields were parsed');
        $this->assertFalse(Upload::wasDropped('POST', false, self::FORM, 8000, 8000), 'exactly the limit is read');
        $this->assertFalse(Upload::wasDropped('POST', false, self::FORM, 9000, 0), 'no limit');
        $this->assertFalse(Upload::wasDropped('POST', false, 'application/json', 9000, 8000), 'a JSON body is never parsed into fields');
        $this->assertFalse(Upload::wasDropped('GET', false, self::FORM, 9000, 8000));
        $this->assertFalse(Upload::wasDropped('POST', false, self::FORM, null, 8000), 'chunked: no declared length');
    }

    // The limit the message names is read the way php.ini writes it
    public function testSizesAreReadAndWrittenInPlainUnits(): void
    {
        $this->assertSame(8 * 1048576, Upload::bytes('8M'));
        $this->assertSame(0, Upload::bytes('0'));
        $this->assertSame('8 MB', Upload::formatSize(8 * 1048576));
        $this->assertSame('1.5 MB', Upload::formatSize(1572864));
    }
}
