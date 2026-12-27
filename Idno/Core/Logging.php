<?php

/**
 * The site's logger, with a level setting
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    use Idno\Common\Component;
    use Psr\Log\LoggerInterface;
    use Psr\Log\LogLevel;

    /**
     * The site's logger: a PSR-3 logger that drops messages below the configured level and writes the rest, one line per
     * line of message, to the log channel it was given. Code that is written with dependency injection asks for
     * `Psr\Log\LoggerInterface` and gets this object.
     *
     * The level is the `loglevel` setting: 0 logs nothing, 1 errors, 2 errors and warnings, 3 adds notices and info, 4 adds
     * debug (and a file and line at the end of each message). Context given to a call is added to the end of the line as JSON,
     * not substituted into the message. Never put request data, secrets or tokens in a message without cleaning it first.
     *
     * Building it also installs the PHP error handler that turns notices, warnings and errors into log lines, and, when the
     * `pedantic_mode` setting is on, throws them as exceptions.
     */
    class Logging extends Component implements LoggerInterface
    {

        /** Log level constants, for the `loglevel` setting and `setLogLevel()` */
        const LEVEL_OFF     = 0;
        const LEVEL_ERROR   = 1;
        const LEVEL_WARNING = 2;
        const LEVEL_INFO    = 3;
        const LEVEL_DEBUG   = 4;

        /** @var int One of the LEVEL_ constants: the most detailed messages that are written */
        public $loglevel_filter = self::LEVEL_DEBUG;
        private $identifier;
        private LoggerInterface $logger;

        /**
         * Create the site's logger and install the PHP error handler (see the class description).
         *
         * @param LoggerInterface $logger       The Monolog channel that writes the lines. Level filtering stays here.
         * @param int $loglevel_filter Log levels to show 0 - off, 1 - errors, 2 - errors & warnings, 3 - errors, warnings and info, 4 - 3 + debug. The site's `loglevel` setting wins when it is set.
         * @param string|null $identifier      Identify this site in the log (defaults to current domain)
         */
        public function __construct(LoggerInterface $logger, $loglevel_filter = 0, $identifier = null)
        {
            $this->logger = $logger;
            if (!$identifier) {
                $identifier = Idno::site()->config()->host;
            }
            if (isset(Idno::site()->config()->loglevel)) {
                $loglevel_filter = Idno::site()->config()->loglevel;
            }

            $this->loglevel_filter = $loglevel_filter;
            $this->identifier = $identifier;

            // Set log to handle PHP errors
            set_error_handler(
                function ($errno, $errstr, $errfile, $errline, $errcontext = []) {

                    if (!(error_reporting() & $errno)) {
                        // This error code is not included in error_reporting
                        return;
                    }

                    $message = "PHP [{$errno}] {$errstr} in {$errfile}:{$errline}";

                    // Pedantic mode
                    if (\Idno\Core\Idno::site()->config()->pedantic_mode) {
                        $this->error($message);
                        throw new \ErrorException($message, 0, $errno, $errfile, $errline);
                    }

                    switch ($errno) {
                        case E_PARSE:
                        case E_ERROR:
                        case E_CORE_ERROR:
                        case E_COMPILE_ERROR:
                        case E_USER_ERROR:
                            $this->error($message);
                            break;

                        case E_WARNING:
                        case E_CORE_WARNING:
                        case E_COMPILE_WARNING:
                        case E_USER_WARNING:
                            $this->warning($message);
                            break;

                        case E_STRICT:
                        case E_NOTICE:
                        case E_DEPRECATED:
                        case E_USER_DEPRECATED:
                        case E_USER_NOTICE:
                            $this->notice($message);
                            break;

                        default:
                            $this->notice("Unknown error type: {$message}");
                            break;
                    }

                }
            );
        }

        /**
         * Sets the log level for the rest of this request.
         *
         * @param int $loglevel One of the LEVEL_ constants
         */
        public function setLogLevel($loglevel)
        {
            $this->loglevel_filter = $loglevel;
        }

        /**
         * Check whether a LogLevel meets the current loglevel_filter.
         *
         * @param  string $level A `Psr\Log\LogLevel` name
         * @return boolean true if messages at this level should be logged
         */
        private function passesFilter($level)
        {
            switch ($level) {
                case LogLevel::EMERGENCY:
                case LogLevel::ALERT:
                case LogLevel::CRITICAL:
                case LogLevel::ERROR:
                    return $this->loglevel_filter >= self::LEVEL_ERROR;
                case LogLevel::WARNING:
                    return $this->loglevel_filter >= self::LEVEL_WARNING;
                case LogLevel::NOTICE:
                case LogLevel::INFO:
                    return $this->loglevel_filter >= self::LEVEL_INFO;
                case LogLevel::DEBUG:
                    return $this->loglevel_filter >= self::LEVEL_DEBUG;
            }
            return false;
        }

        /**
         * Write a message to the log, if its level passes the filter. A multi-line message is written as one line per line. The
         * older call `log($message, $numericLevel)` with a LEVEL_ constant is still understood. Emergency, alert and critical count as errors, and
         * notice as info, for the filter.
         *
         * @param string|mixed $level   A `Psr\Log\LogLevel` name
         * @param string       $message The text to log; in the older call, the LEVEL_ constant (and the text is in $level)
         * @param array        $context Added to the end of the message as JSON
         */
        public function log($level, $message = '', array $context = array()): void
        {
            // backward compatibility: log($message, $numericLevel) calling convention
            if (is_string($level) && is_int($message)) {
                $temp = $level;
                if ($message === self::LEVEL_ERROR) {
                    $level = LogLevel::ERROR;
                } elseif ($message === self::LEVEL_WARNING) {
                    $level = LogLevel::WARNING;
                } elseif ($message === self::LEVEL_INFO) {
                    $level = LogLevel::INFO;
                } elseif ($message === self::LEVEL_DEBUG) {
                    $level = LogLevel::DEBUG;
                }
                $message = $temp;
            }

            // See if this message isn't filtered out
            if ($this->passesFilter($level)) {

                $stats = \Idno\Core\Idno::site()->statistics();
                if (!empty($stats)) {
                    $stats->increment("log.$level");
                }

                // Construct log message
                // Trace for debug (when filtering is set to debug, always add a trace)
                $trace = "";
                if ($this->loglevel_filter == self::LEVEL_DEBUG) {
                    $backtrace = @debug_backtrace(false, 3);
                    foreach (array_reverse($backtrace) as $frame) {
                        if (isset($frame['class']) && isset($frame['file']) && isset($frame['line']) /*&& $frame['class'] !== 'Idno\Core\Logging'*/) {
                            $trace = " [{$frame['file']}:{$frame['line']}]";
                            break;
                        }
                    }
                }

                if ($context) {
                    // borrowed from Monolog's LineFormatter
                    if (is_bool($context)) {
                        $context = $context ? 'true' : 'false';
                    } else if (is_scalar($context)) {
                        $context = (string) $context;
                    } else {
                        $context = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                    $message .= ' ' . $context;
                }

                $lines = 0;
                $message = explode("\n", $message);
                foreach ($message as $log) {
                    $logline = "Idno ({$this->identifier}): $level - " . rtrim($log);

                    if ($lines == count($message)-1) {
                        $logline.=$trace;
                    }

                    // The line is complete, so the channel gets no context to interpolate.
                    $this->logger->log($level, $logline);

                    $lines ++;
                }
            }
        }

        /**
         * System is unusable.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function emergency($message, array $context = array()): void
        {
            $this->log(LogLevel::EMERGENCY, $message, $context);
        }

        /**
         * Action must be taken immediately.
         *
         * Example: Entire website down, database unavailable, etc. This should
         * trigger the SMS alerts and wake you up.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function alert($message, array $context = array()): void
        {
            $this->log(LogLevel::ALERT, $message, $context);
        }

        /**
         * Critical conditions.
         *
         * Example: Application component unavailable, unexpected exception.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function critical($message, array $context = array()): void
        {
            $this->log(LogLevel::CRITICAL, $message, $context);
        }

        /**
         * Runtime errors that do not require immediate action but should typically
         * be logged and monitored.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function error($message, array $context = array()): void
        {
            $this->log(LogLevel::ERROR, $message, $context);
        }

        /**
         * Exceptional occurrences that are not errors.
         *
         * Example: Use of deprecated APIs, poor use of an API, undesirable things
         * that are not necessarily wrong.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function warning($message, array $context = array()): void
        {
            $this->log(LogLevel::WARNING, $message, $context);
        }

        /**
         * Normal but significant events.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function notice($message, array $context = array()): void
        {
            $this->log(LogLevel::NOTICE, $message, $context);
        }

        /**
         * Interesting events.
         *
         * Example: User logs in, SQL logs.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function info($message, array $context = array()): void
        {
            $this->log(LogLevel::INFO, $message, $context);
        }

        /**
         * Detailed debug information.
         *
         * @param string $message The text to log; a multi-line message is written as one line per line
         * @param array  $context Values added to the end of the line as JSON
         */
        public function debug($message, array $context = array()): void
        {
            $this->log(LogLevel::DEBUG, $message, $context);
        }


        /**
         * Tries to email the people named in the `oops_notify` setting when a fatal error occurs or an exception is caught.
         * It does nothing when the setting is empty, and it never throws, so it is safe to call from an exception handler:
         * a failure is logged by class name only. The mail names the site, the message, the signed-in member's id, the browser,
         * and the request's query string and referrer with secrets removed.
         *
         * @param string $message What went wrong, including the file and line
         * @param string $title   The kind of error, used in the subject
         */
        public static function oopsAlert($message, $title = "")
        {
            // Called from the exception handler and the fatal-error shutdown function: whatever goes wrong
            // here (a template, the mailer, a missing service) must not escape into a handler that is
            // already handling an error.
            $bufferLevel = ob_get_level();
            try {

                $config = \Idno\Core\idno::site()->config();

                if (!empty($config) && !empty($config->oops_notify)) {

                    $notify = $config->oops_notify;
                    if (!is_array($notify)) {
                        $notify = [$notify];
                    }

                    foreach ($notify as $emailaddress) {
                        if (!empty($emailaddress) && filter_var($emailaddress, FILTER_VALIDATE_EMAIL)) {

                            $vars = [
                                'site' => $config->getDisplayURL(),
                                'title' => $title,
                                'message' => $message,
                                'user' => 'UNKNOWN',

                                'agent' => '',
                                'qs' => '',
                                'referrer' => '',
                            ];

                            $id = \Idno\Core\Idno::site()->session()->currentUserId();
                            if (!empty($id)) {
                                $vars['user'] = $id;
                            }

                            if (!empty($_SERVER['HTTP_USER_AGENT'])) {
                                $vars['agent'] = $_SERVER['HTTP_USER_AGENT'];
                            }

                            if (!empty($_SERVER['QUERY_STRING'])) {
                                $vars['qs'] = \Idno\Core\QueryRedactor::query((string) $_SERVER['QUERY_STRING']);
                            }

                            if (!empty($_SERVER['HTTP_REFERER'])) {
                                $vars['referrer'] = \Idno\Core\QueryRedactor::uri((string) $_SERVER['HTTP_REFERER']);
                            }

                            $email = new Email();
                            try {
                                // The template writes the subject: the site's host name and the kind of error
                                $email->setBodyFromTemplate('admin/oops', $vars);
                            } catch (\Throwable $drawing) {
                                // A broken engine or an unloadable template must not cost the owner the alert: a short plain text
                                // body is built here, with the facts the text template prints (the site and the message, which
                                // carries the file and line) and nothing from the request.
                                \Idno\Templating\OutputBuffers::endDownTo($bufferLevel);
                                try {
                                    \Idno\Core\Idno::site()->logging()->error('Could not draw the alert: ' . get_class($drawing));
                                } catch (\Throwable $ignored) {
                                }
                                $email = new Email();
                                $email->setSubject($config->host . ": $title");
                                $email->setTextBody("Ooops!\n======\n\nAn error occured on your Idno site " . $vars['site'] . "!\n\n" . (is_scalar($message) ? (string) $message : '') . "\n");
                            }
                            $email->addTo($emailaddress);
                            $email->send();

                        }
                    }
                }
            } catch (\Throwable $e) {
                // A template that threw leaves its output buffer open: close it, discarding what it drew.
                \Idno\Templating\OutputBuffers::endDownTo($bufferLevel);
                try {
                    \Idno\Core\Idno::site()->logging()->error('Could not send the alert: ' . get_class($e));
                } catch (\Throwable $ignored) {
                }
            }
        }

    }

    // @deprecated Use Logging::LEVEL_* class constants instead. Kept for backward compatibility.
    define('LOGLEVEL_OFF', Logging::LEVEL_OFF);
    define('LOGLEVEL_ERROR', Logging::LEVEL_ERROR);
    define('LOGLEVEL_WARNING', Logging::LEVEL_WARNING);
    define('LOGLEVEL_INFO', Logging::LEVEL_INFO);
    define('LOGLEVEL_DEBUG', Logging::LEVEL_DEBUG);
}
