<?php

namespace IdnoPlugins\Atmosphere\Tests {

    use IdnoPlugins\Atmosphere\Main;

    /**
     * A session message is printed as markup, so what a remote server, the request or an exception put in one is escaped first.
     */
    class SessionMessagesTest extends \Tests\IdnoTestCase
    {
        public function testWhatIsNotFixedTextIsEscaped(): void
        {
            $hostile = "\"><x-canary a='1";

            $message = Main::sessionMessage('Connected (%s).', $hostile);

            $this->assertSame('Connected (&quot;&gt;&lt;x-canary a=&#039;1).', $message);
            $this->assertStringNotContainsString('<x-canary', $message);
        }

        public function testTheTextAroundItIsEscapedToo(): void
        {
            $this->assertSame('Failed: &lt;b&gt;one&lt;/b&gt; &amp;amp; two', Main::sessionMessage('Failed: <b>one</b> &amp; %s', 'two'));
        }

        /**
         * Every message the plugin's controllers add is escaped fixed text or goes through Main::sessionMessage().
         */
        public function testEveryMessageTheControllersAddIsEscaped(): void
        {
            $found = 0;
            foreach (glob(dirname(__DIR__) . '/Http/*.php') ?: [] as $file) {
                $source = (string) file_get_contents($file);
                preg_match_all('/messages->add(?:Error)?\(\s*(.*?)\s*\);\n/s', $source, $calls);
                foreach ($calls[1] as $argument) {
                    ++$found;
                    $this->assertTrue(
                        preg_match('/^htmlspecialchars\(/', $argument) === 1 || preg_match('/^Main::sessionMessage\(/', $argument) === 1,
                        basename($file) . ': ' . $argument
                    );
                }
            }
            $this->assertGreaterThan(5, $found, 'the controllers were found');
        }
    }
}
