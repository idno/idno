<?php

namespace Tests\Core {

    /**
     * The command-line scripts boot the whole site (or install one), so a request for one over HTTP must end
     * at once with a 404, whatever the web server's own rules are. They are requested here from PHP's built-in
     * web server, in its own process, with no router in front of it.
     */
    class CommandLineScriptsTest extends \PHPUnit\Framework\TestCase
    {
        private $process;
        private $port;

        protected function setUp(): void
        {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if (!$socket) {
                $this->markTestSkipped('No free port: ' . $error);
            }
            $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
            fclose($socket);

            $this->process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', dirname(__DIR__, 2)],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            for ($i = 0; $i < 50; $i++) {
                $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
                if ($connection) {
                    fclose($connection);

                    return;
                }
                usleep(100000);
            }
            $this->markTestSkipped('The built-in web server did not start');
        }

        protected function tearDown(): void
        {
            if (is_resource($this->process)) {
                proc_terminate($this->process);
                proc_close($this->process);
            }
        }

        /**
         * A site's console script (and the installer's) answering a visitor's request, which started the whole
         * site (or an installation) from the web.
         */
        public function testCommandLineScriptsAnswer404WhenRequestedOverHTTP()
        {
            foreach (['/idno.php', '/known.php', '/warmup/CLI/CLIInstaller.php'] as $path) {
                $body = @file_get_contents('http://127.0.0.1:' . $this->port . $path, false, stream_context_create(['http' => ['ignore_errors' => true]]));
                $this->assertStringContainsString(' 404 ', $http_response_header[0], $path);
                // The only thing a web SAPI prints is the script's first line, which PHP's CLI skips
                $this->assertContains(trim((string) $body), ['', '#!/usr/bin/php -q'], $path . ' answered with its content');
            }
        }

        /**
         * Catches: on a host whose `php` is the CGI binary, `./idno.php service-event-queue` (or any command run
         * from cron) exiting at once with nothing done, so the queue worker never delivered anything.
         */
        public function testTheConsoleRunsUnderTheCgiBinaryFromAShell()
        {
            $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi';
            if (!is_executable($cgi)) {
                $this->markTestSkipped('No php-cgi beside ' . PHP_BINARY);
            }
            $output = shell_exec(
                'cd ' . escapeshellarg(dirname(__DIR__, 2)) . ' && env -u REQUEST_METHOD -u GATEWAY_INTERFACE '
                . escapeshellarg($cgi) . ' -q -d display_errors=0 idno.php list 2>/dev/null'
            );
            // The console started (php-cgi before PHP 8.5 passes no arguments, and the console then lists its commands too)
            $this->assertStringContainsString('Idno Console', (string) $output);
        }
    }
}
