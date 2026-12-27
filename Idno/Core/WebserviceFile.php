<?php

/**
 * A file on disk that you want to upload as part of a web service call, with the name and
 * content type the receiving server should see.
 *
 * Pass one as a value in the `$params` of Webservice::post() (or put) and it is sent as a
 * multipart file part. For callers that still write the old curl form (`@/path/file.jpg;filename=a.jpg;type=image/jpeg`),
 * createFromCurlString() turns that string into one of these.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    /**
     * A file on disk to upload in a web service call, with the name and content type to send.
     */
    class WebserviceFile
    {

        private $file;
        private $name;
        private $mime;

        /**
         * @param string $file Path of the file on disk.
         * @param string $mime Content type to send, such as `image/jpeg`.
         * @param string $name File name to send, such as `photo.jpg`.
         */
        function __construct($file, $mime, $name)
        {
            $this->file = $file;
            $this->mime = $mime;
            $this->name = $name;
        }

        /**
         * The file in the form curl's multipart option takes: a CURLFile where the class exists,
         * otherwise the old `@path;filename=...;type=...` string.
         *
         * @return \CURLFile|string A CURLFile for the file, or the old `@` string where CURLFile does not exist
         */
        function getCurlParameters()
        {

            if (class_exists('CURLFile')) {
                return new \CURLFile($this->file, $this->mime, $this->name);
            } else {
                return "@{$this->file};filename={$this->name};type={$this->mime}";
            }
        }

        /**
         * The file as a part of a multipart body, for the HTTP client. An empty name or type
         * is left for the library to work out from the path.
         *
         * @return \Symfony\Component\Mime\Part\DataPart The file as a body part
         *
         * @throws \InvalidArgumentException when the file cannot be read
         */
        function getDataPart(): \Symfony\Component\Mime\Part\DataPart
        {
            return \Symfony\Component\Mime\Part\DataPart::fromPath($this->file, $this->name ?: null, $this->mime ?: null);
        }

        /**
         * Converts an "@" formatted file string (`@/path/file.jpg;filename=a.jpg;type=image/jpeg`)
         * into a WebserviceFile.
         *
         * @param  string $fileuploadstring The `@` string: the path after the "@", then optional `filename=` and `type=`
         *                                parts, separated by semicolons
         * @return WebserviceFile|false False when the string does not start with "@", or names no
         *                              file, or the file does not exist.
         */
        static function createFromCurlString($fileuploadstring)
        {
            if ($fileuploadstring[0] == '@') {
                $bits = explode(';', $fileuploadstring);

                $file = $name = $mime = null;

                foreach ($bits as $bit) {
                    // File
                    if ($bit[0] == '@') {
                        $file = trim($bit, '@ ;');
                    }
                    if (strpos($bit, 'filename') !== false) {
                        $tmp = explode('=', $bit);
                        $name = trim($tmp[1], ' ;');
                    }
                    if (strpos($bit, 'type') !== false) {
                        $tmp = explode('=', $bit);
                        $mime = trim($tmp[1], ' ;');
                    }
                }

                if ($file) {

                    if (file_exists($file)) {
                        return new WebserviceFile($file, $mime, $name);
                    }
                }
            }

            return false;
        }

    }

}
