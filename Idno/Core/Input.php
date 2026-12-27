<?php

    /**
     * Helpers for reading values a request sent.
     *
     * New code takes input from the Request instead. These stay for plugins that still call them.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * Static helpers for reading a request's input values, kept for plugins that still call them.
     */
    class Input extends \Idno\Common\Component
    {

        /**
         * Retrieves input from $_REQUEST, and performs optional filtering.
         *
         * Returns null for an empty name. The filter, when given, runs on whatever value results,
         * including the default.
         *
         * @param  string        $name    Name of the input variable
         * @param  mixed         $default A default return value if no value specified (default: null)
         * @param  callable|null $filter  Called as `function($name, $value)`, returning the filtered value.
         * @return mixed The value the request sent, else the default (passed through the filter, if there is one); null for an empty name
         */
        public static function getInput($name, $default = null, callable $filter = null)
        {
            if (!empty($name)) {
                $value = null;
                if (isset($_REQUEST[$name])) {
                    $value = $_REQUEST[$name];
                }
                if (($value===null) && ($default!==null)) {
                    $value = $default;
                }
                if (!$value!==null) {
                    if (isset($filter) && is_callable($filter)) {
                        $value = call_user_func($filter, $name, $value);
                    }

                    // TODO, we may want to add some sort of system wide default filter for when $filter is null

                    return $value;
                }
            }

            return null;
        }

        /**
         * A value from a request as one text: the value when it is a text or a number, and the
         * default for anything else (an array, which is what name[]=x and name[$gt]=x arrive
         * as, an object of a JSON body, true, false, nothing). Use it before you treat a request
         * value as text, since a visitor can send an array where you expect a string.
         *
         * @param  mixed  $value   The value a request sent
         * @param  string $default What to return when the value is not a text or a number
         * @return string The value as text, or $default when it is neither a string nor a number
         */
        public static function text($value, $default = '')
        {
            if (is_string($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }

            return (string) $default;
        }

        /**
         * Retrieve files from input.
         * Retrieve a formatted files array from input, if multiple files are found, this will be turned into
         * a sensible structure: a list with one entry per file, each with `name`, `type`, `tmp_name`,
         * `error` and `size`. A single file is returned as PHP gave it.
         *
         * @deprecated Read files with `Idno::site()->currentPage()->uploads($name)`: it works on a page a controller serves and
         *             gives each file its own state. Kept for third-party code, which still reads PHP's $_FILES here.
         * @param  string $name Name of the file field.
         * @return array The entry PHP gave for a single file, or the list of entries
         */
        public static function getFiles($name)
        {

            $files = $_FILES[$name];
            if (!is_array($files['name'])) {
                return $files; // Short circuit if there's only one entry for a name
            }

            // Normalize file array,
            // HT: https://gist.github.com/umidjons/9893735
            $_files = [];
            $_files_count = count($files['name']);
            $_files_keys = array_keys($files);

            for ($i = 0; $i < $_files_count; $i++) {
                foreach ($_files_keys as $key) {
                    $_files[$i][$key] = $files[$key][$i];
                }
            }

            return $_files;
        }

    }

}

