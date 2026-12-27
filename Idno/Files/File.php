<?php

namespace Idno\Files {

    /**
     * A stored file, as a file store hands it back: something you can read bytes from, stream, measure, copy out
     * to disk or delete. Each file store (local disk, S3 and so on) has its own subclass.
     *
     * The entity that describes an uploaded file and who may see it is Idno\Entities\File. This class is only the bytes.
     *
     * @package Idno\Files
     */
    abstract class File
    {

        /** @var array what the store knows about the file (name, content type, owner and so on) */
        public $metadata = array();
        /** @var mixed the store's id for the file */
        public $_id;
        /** @var array the store's raw record of the file */
        public $file = array();

        /**
         * Turns a size in bytes into a short readable form, rounded to two decimals: 1536 becomes "1.5 KB". The units
         * run from B to TB, and a negative size counts as 0.
         *
         * @param  int|float $bytes The size in bytes
         * @return string The size with its unit, such as "1.5 KB"
         */
        static function describeFileSize($bytes)
        {
            $units = array('B', 'KB', 'MB', 'GB', 'TB');

            $bytes = max($bytes, 0);
            $pow   = floor(($bytes ? log($bytes) : 0) / log(1024));
            $pow   = min($pow, count($units) - 1);

            $bytes /= (1 << (10 * $pow));

            return round($bytes, 2) . ' ' . $units[$pow];

        }

        /**
         * Reads the whole file into memory.
         *
         * @return mixed The file's bytes, or null when they cannot be read
         */
        abstract function getBytes();

        /**
         * Sends the file's bytes straight to the output, without loading them all into memory first.
         */
        abstract function passThroughBytes();

        /**
         * Opens the file as a PHP stream resource that can be read from.
         *
         * @return resource|false The stream, or false when the file cannot be read
         */
        abstract function getResource();

        /**
         * The name the file was stored under, as a person would know it (not the store's id).
         */
        abstract function getFilename();

        /**
         * The size of the file in bytes.
         */
        abstract function getSize();

        /**
         * Copies the contents of this file out to a path on disk.
         *
         * @param  string $path Where to write the file
         * @return mixed False when the file cannot be read or the path cannot be written
         */
        abstract function write($path);

        /**
         * The same as delete().
         *
         * @return mixed What delete() returns
         */
        function remove()
        {
            return $this->delete();
        }

        /**
         * Removes the file from the store.
         *
         * @return mixed False when the store refuses
         */
        abstract function delete();

    }

}

