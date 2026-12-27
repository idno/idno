<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Page;

use Idno\Http\Page\LogText;
use PHPUnit\Framework\TestCase;

/** Request values put in a log line lose their control characters and are cut to a length. */
final class LogTextTest extends TestCase
{
    /**
     * Catches: a request value with a line break writing a second, forged line into the log, or a huge value filling it.
     */
    public function testControlCharactersAreReplacedAndTheLengthIsBounded(): void
    {
        $this->assertSame('a?b?c', LogText::clean("a\nb\x7fc"));
        $this->assertSame(200, strlen(LogText::clean(str_repeat('x', 500))));
        $this->assertSame('xxx', LogText::clean('xxxxx', 3));
    }
}
