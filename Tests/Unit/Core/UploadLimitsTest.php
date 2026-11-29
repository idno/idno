<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Idno\Core\Upload;
use PHPUnit\Framework\TestCase;

final class UploadLimitsTest extends TestCase
{
    // A form that promises "up to 64 MB" when the request (post_max_size) is cut at 8 MB sends a file PHP then throws away
    public function testTheLimitStatedIsTheSmallerOfTheTwoPhpSettings(): void
    {
        $this->assertSame(8 * 1048576, Upload::smallerLimit(64 * 1048576, 8 * 1048576));
        $this->assertSame(2 * 1048576, Upload::smallerLimit(2 * 1048576, 8 * 1048576));
    }

    // A setting of 0 means no limit: it must never be read as "nothing may be uploaded"
    public function testNoLimitIsNotTheSmallestLimit(): void
    {
        $this->assertSame(2 * 1048576, Upload::smallerLimit(2 * 1048576, 0));
        $this->assertSame(0, Upload::smallerLimit(0, 0));
    }

    // What the running server says is the same rule applied to its own two settings
    public function testTheServersFileLimitFollowsItsTwoSettings(): void
    {
        $this->assertSame(Upload::smallerLimit(Upload::bytes(ini_get('upload_max_filesize')), Upload::maxRequestSize()), Upload::maxFileSize());
    }
}
