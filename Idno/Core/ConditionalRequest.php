<?php

namespace Idno\Core {

    /**
     * Whether a client's copy of a page is current (`If-Modified-Since`). Pure: it reads nothing from the request.
     */
    class ConditionalRequest
    {

        /**
         * The instant an HTTP-date names, or null when the value is not one: it must be exactly one of the three
         * forms a recipient accepts (IMF-fixdate, the obsolete RFC 850 form and asctime), in GMT, with the day name
         * the date really has. Never strtotime(), which reads words such as "tomorrow" and bare numbers.
         */
        public static function parseHttpDate(string $value): ?int
        {
            $forms = [
                ['D, d M Y H:i:s \G\M\T', fn(int $t): string => gmdate('D, d M Y H:i:s \G\M\T', $t)],
                ['l, d-M-y H:i:s \G\M\T', fn(int $t): string => gmdate('l, d-M-y H:i:s \G\M\T', $t)],
                ['D M j H:i:s Y', fn(int $t): string => gmdate('D M ', $t) . str_pad(gmdate('j', $t), 2, ' ', STR_PAD_LEFT) . gmdate(' H:i:s Y', $t)],
            ];
            foreach ($forms as [$format, $write]) {
                // asctime pads a one-digit day with a space, which `j` does not read
                $candidate = $format === 'D M j H:i:s Y' ? (string)preg_replace('/\A(\w{3} \w{3}) ( \d)/', '$1$2', $value) : $value;
                $date      = \DateTimeImmutable::createFromFormat('!' . $format, $candidate, new \DateTimeZone('UTC'));
                $errors    = \DateTimeImmutable::getLastErrors();
                if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                    continue;
                }
                $timestamp = $date->getTimestamp();
                if ($write($timestamp) === $value) {
                    return $timestamp;
                }
            }

            return null;
        }

        /**
         * Whether the client's copy is current: a GET or HEAD without If-None-Match (which makes If-Modified-Since
         * ignored, RFC 9110 13.1.3), whose If-Modified-Since is an HTTP-date that is not before the last change.
         * A last change that is missing, zero or not a number is never current.
         *
         * @param string $method          The request method
         * @param array  $headers         Request headers, as Page::getallheaders() gives them
         * @param mixed  $lastChange      Timestamp of the page's last change
         */
        public static function notModified(string $method, array $headers, $lastChange): bool
        {
            if (!in_array(strtoupper($method), ['GET', 'HEAD'], true) || isset($headers['If-None-Match'])) {
                return false;
            }
            if (!is_numeric($lastChange) || (int)$lastChange <= 0 || !isset($headers['If-Modified-Since']) || !is_string($headers['If-Modified-Since'])) {
                return false;
            }
            $since = self::parseHttpDate($headers['If-Modified-Since']);

            return $since !== null && (int)$lastChange <= $since;
        }
    }
}
