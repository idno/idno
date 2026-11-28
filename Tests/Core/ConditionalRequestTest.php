<?php

namespace Tests\Core {

    use Idno\Core\ConditionalRequest;
    use PHPUnit\Framework\TestCase;

    /**
     * A reader or feed client holding a copy from before an edit must be sent the edited page, and one holding a
     * current copy must be told so; a garbage date must never make a page look unchanged.
     */
    class ConditionalRequestTest extends TestCase
    {
        const CHANGE = 1700000000; // Tue, 14 Nov 2023 22:13:20 GMT

        public static function dates()
        {
            return [
                'IMF-fixdate'  => ['Tue, 14 Nov 2023 22:13:20 GMT', self::CHANGE],
                'RFC 850'      => ['Tuesday, 14-Nov-23 22:13:20 GMT', self::CHANGE],
                'asctime'      => ['Tue Nov 14 22:13:20 2023', self::CHANGE],
                'asctime, one-digit day' => ['Fri Nov  3 01:02:03 2023', 1698973323],
            ];
        }

        /**
         * @dataProvider dates
         */
        public function testHttpDateFormatsAreRead($value, $expected)
        {
            $this->assertSame($expected, ConditionalRequest::parseHttpDate($value));
        }

        public static function notDates()
        {
            return ['word' => ['tomorrow'], 'number' => ['1700000000'], 'empty' => [''],
                'wrong day name' => ['Mon, 14 Nov 2023 22:13:20 GMT'], 'not GMT' => ['Tue, 14 Nov 2023 22:13:20 +0100'],
                'no such day' => ['Tue, 31 Nov 2023 22:13:20 GMT'], 'trailing text' => ['Tue, 14 Nov 2023 22:13:20 GMT now']];
        }

        /**
         * @dataProvider notDates
         */
        public function testWhatIsNotAnHttpDateIsRefused($value)
        {
            $this->assertNull(ConditionalRequest::parseHttpDate($value));
        }

        private function ask($since, $change = self::CHANGE, $method = 'GET', $extra = [])
        {
            return ConditionalRequest::notModified($method, array_merge(['If-Modified-Since' => $since], $extra), $change);
        }

        public function testAnOlderCopyIsSentTheEditedPage()
        {
            $this->assertFalse($this->ask(gmdate('D, d M Y H:i:s \G\M\T', self::CHANGE - 60)));
        }

        public function testACurrentOrNewerCopyIsToldItIsCurrent()
        {
            $this->assertTrue($this->ask(gmdate('D, d M Y H:i:s \G\M\T', self::CHANGE)));
            $this->assertTrue($this->ask(gmdate('D, d M Y H:i:s \G\M\T', self::CHANGE + 3600)));
        }

        public function testOnlyGetAndHeadWithoutIfNoneMatchAreAnswered()
        {
            $current = gmdate('D, d M Y H:i:s \G\M\T', self::CHANGE);
            $this->assertTrue($this->ask($current, self::CHANGE, 'HEAD'));
            $this->assertFalse($this->ask($current, self::CHANGE, 'POST'));
            $this->assertFalse($this->ask($current, self::CHANGE, 'GET', ['If-None-Match' => '"x"']));
        }

        public function testAGarbageDateOrMissingChangeIsNeverCurrent()
        {
            $this->assertFalse($this->ask('tomorrow'));
            foreach ([0, null, '', 'abc', false] as $change) {
                $this->assertFalse($this->ask('Tue, 14 Nov 2030 22:13:20 GMT', $change));
            }
            $this->assertFalse(ConditionalRequest::notModified('GET', [], self::CHANGE));
        }
    }
}
