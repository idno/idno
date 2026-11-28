<?php

namespace Tests\Core {

    use Idno\Core\Idno;
    use Tests\SmtpSink;

    /**
     * What a request carries to prove who it is (an API signature, a member's API key, an access
     * token) is never written to the site's log, the administrator's error mail or the
     * diagnostics report, because whoever can read those could use it.
     *
     * The requests of the first tests are made in a process of their own with the log at debug
     * level and its output in a file. These tests need the database (see IDNO_DOMAIN / IDNO_PORT).
     */
    class CredentialLogTest extends \Tests\BrowserTestCase
    {

        private static $member;
        private $sink;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$member = static::member('credlog');
        }

        protected function tearDown(): void
        {
            if ($this->sink) {
                $this->sink->stop();
                $this->sink = null;
            }
            parent::tearDown();
        }

        /// Run the helper and return everything it wrote to the log
        private function logOf(array $arguments): string
        {
            $file = tempnam(sys_get_temp_dir(), 'idno-credential-log-');
            $command = array_merge([PHP_BINARY, '-d', 'error_log=' . $file, '-d', 'display_errors=0', __DIR__ . '/fixtures/credential_log.php'], $arguments);
            $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            proc_close($process);
            $log = (string) file_get_contents($file);
            unlink($file);

            return $log;
        }

        // Catches: a wrong signature making the site log the signature that would have been right
        // for that address (a working credential), the key, or what the client sent
        public function testASignedRequestWithAWrongSignatureLogsNoSignatureAndNoKey()
        {
            $key = static::$member->getAPIkey();
            $address = '/content/all/?q=1';
            $right = base64_encode(hash_hmac('sha256', $address, $key, true));
            $wrong = base64_encode(hash_hmac('sha256', 'another address', $key, true));

            $log = $this->logOf(['signed', static::$member->getHandle(), $wrong]);

            $this->assertStringContainsString('API auth failed signature validation', $log, 'The helper should have reached the check.');
            $this->assertStringNotContainsString($right, $log);
            $this->assertStringNotContainsString($wrong, $log);
            $this->assertStringNotContainsString($key, $log);
        }

        // Catches: the Micropub endpoint writing the access token and the post's fields to the log
        public function testAMicropubPostLogsNeitherItsAccessTokenNorItsFields()
        {
            $token = bin2hex(random_bytes(16));

            $log = $this->logOf(['micropub', $token]);

            $this->assertStringContainsString('MicroPub endpoint pinged', $log, 'The helper should have reached the endpoint.');
            $this->assertStringNotContainsString($token, $log);
        }

        // Catches: the administrator's error mail repeating an access token, code or form token
        // that was in the address of the failing request or of the page it came from
        public function testTheErrorMailHasNoCredentialFromTheAddress()
        {
            $this->sink = SmtpSink::start();
            $this->sink->configure();
            $config = Idno::site()->config();
            $before = $config->oops_notify;
            $server = [$_SERVER['QUERY_STRING'] ?? null, $_SERVER['HTTP_REFERER'] ?? null];
            $config->oops_notify = 'admin@example.com';
            $_SERVER['QUERY_STRING'] = 'page=2&access_token=secret-token-1&code=secret-code-2';
            $_SERVER['HTTP_REFERER'] = 'https://example.org/back?__bTk=secret-form-3&key=secret-key-4&x=ok';
            try {
                \Idno\Core\Logging::oopsAlert('Something failed', 'Error');
            } finally {
                $config->oops_notify = $before;
                foreach (['QUERY_STRING', 'HTTP_REFERER'] as $i => $name) {
                    if ($server[$i] === null) {
                        unset($_SERVER[$name]);
                    } else {
                        $_SERVER[$name] = $server[$i];
                    }
                }
            }

            $mail = $this->sink->lastTo('admin@example.com');
            $this->assertNotNull($mail, 'The administrator should have been mailed.');
            $this->assertStringNotContainsString('secret-', $mail['text']);
            $this->assertStringContainsString('page=2', $mail['text'], 'What is no credential is still shown.');
            $this->assertStringContainsString('x=ok', $mail['text']);
        }
    }

}
