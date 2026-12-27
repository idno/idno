<?php

namespace Tests\Core {

    /**
     * Pages that catch an exception and put its message in a session message (which the
     * visitor is shown) go through \Idno\Core\ExceptionMessage::forVisitor(), so that a
     * technical message (see ExceptionMessageTest) is shown only in debug mode. The
     * Atmosphere's failures are driven over HTTP in its own tests, which cannot make the
     * remote server fail, so these call sites are also pinned by their source.
     */
    class ExceptionMessageCallSitesTest extends \Tests\IdnoTestCase
    {

        /**
         * The source files whose session error messages must go through the visitor-safe exception message.
         *
         * @return array<int, array{string}> One case per file, holding its path from the root of the site.
         */
        public static function pages()
        {
            return [
                ['IdnoPlugins/Atmosphere/Http/AccountController.php'],
            ];
        }

        /**
         * A session error message in the file is never a raw exception message, and the file shows exceptions through the visitor-safe message.
         *
         * @dataProvider pages
         *
         * @param string $file Path of the source file to read, from the root of the site.
         */
        public function testASessionErrorMessageNeverHoldsARawExceptionMessage($file)
        {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            $this->assertNotFalse($source, $file);

            $calls = preg_match_all('/addError(?:Message)?\((?:[^;]|;(?!\s*\n))*?\);/s', $source, $matches);
            $this->assertGreaterThan(0, $calls);
            $shown = 0;
            foreach ($matches[0] as $call) {
                $this->assertStringNotContainsString('->getMessage()', $call, $file . ': ' . $call);
                if (strpos($call, 'ExceptionMessage::forVisitor($e)') !== false) {
                    $shown++;
                }
            }
            $this->assertGreaterThan(0, $shown, $file . ' shows an exception through ExceptionMessage::forVisitor()');
        }

        public function testATechnicalMessageOfTheAtProtocolClientIsNotShownOutsideDebugMode()
        {
            $debug = \Idno\Core\Idno::site()->config()->debug;
            \Idno\Core\Idno::site()->config()->debug = false;
            try {
                $e = new \Idno\Exceptions\TechnicalException('Token exchange failed: server-detail');
                $this->assertStringNotContainsString('server-detail', \Idno\Core\ExceptionMessage::forVisitor($e));
                \Idno\Core\Idno::site()->config()->debug = true;
                $this->assertStringContainsString('server-detail', \Idno\Core\ExceptionMessage::forVisitor($e));
            } finally {
                \Idno\Core\Idno::site()->config()->debug = $debug;
            }
        }

    }

}
