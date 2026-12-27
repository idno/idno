<?php

namespace Idno\Files {

    /**
     * A place that can store files and hand them back, such as the local disk or an S3-compatible service. Each
     * kind of file store has its own subclass; the site talks to the one it is configured with through this
     * interface.
     *
     * @package Idno\Files
     */

    abstract class FileSystem
    {

        /**
         * Looks a stored file up by the id the store gave it.
         *
         * @param  mixed $_id The id the store gave the file
         * @return mixed A Idno\Files\File, or a false value when there is no such file
         */
        abstract function findOne($_id);

        /**
         * Stores the file that is at a path on disk, along with its metadata.
         *
         * @param  string $file_path The file to store
         * @param  array  $metadata  What to record about it (name, content type and so on)
         * @param  array  $options   Store-specific options
         * @return mixed The id the store gave the file, or false when it could not be stored
         */
        abstract function storeFile($file_path, $metadata, $options = []);

        /**
         * Stores a file whose contents are already in memory, along with its metadata.
         *
         * @param  string $content  The file's bytes
         * @param  array  $metadata What to record about it (name, content type and so on)
         * @param  array  $options  Store-specific options
         * @return mixed The id the store gave the file, or false when it could not be stored
         */
        abstract function storeContent($content, $metadata, $options = []);

        /**
         * Merge $metadata into the stored metadata of the file with ID $id.
         * Filesystems that can't update metadata may leave this default in
         * place, in which case entity-based file access control is not applied.
         *
         * @param  string $id       The id of the stored file
         * @param  array  $metadata The metadata values to set
         * @return bool True if the metadata is stored (or was already current)
         */
        public function updateMetadata($id, array $metadata)
        {
            return false;
        }

        /**
         * Turns the code PHP gives a failed upload (one of the `UPLOAD_ERR_*` values) into a sentence in the site's
         * language.
         *
         * @param  int|string $code The upload error code
         * @return string The message
         * @see    https://www.php.net/manual/en/features.file-upload.errors.php
         */
        public static function getUploadErrorCodeMessage($code)
        {

            $code = intval($code);

            $array = [
                UPLOAD_ERR_OK         => 'There is no error, the file uploaded with success',
                UPLOAD_ERR_INI_SIZE   => 'The uploaded file exceeds the upload_max_filesize directive in php.ini',
                UPLOAD_ERR_FORM_SIZE  => 'The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form',
                UPLOAD_ERR_PARTIAL    => 'The uploaded file was only partially uploaded',
                UPLOAD_ERR_NO_FILE    => 'No file was uploaded',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
                UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload.',
            ];

            $language = \Idno\Core\Idno::site()->language();
            if (!empty($language)) {
                $array = [
                    UPLOAD_ERR_OK         => $language->_('There is no error, the file uploaded with success'),
                    UPLOAD_ERR_INI_SIZE   => $language->_('The uploaded file exceeds the upload_max_filesize directive in php.ini'),
                    UPLOAD_ERR_FORM_SIZE  => $language->_('The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form'),
                    UPLOAD_ERR_PARTIAL    => $language->_('The uploaded file was only partially uploaded'),
                    UPLOAD_ERR_NO_FILE    => $language->_('No file was uploaded'),
                    UPLOAD_ERR_NO_TMP_DIR => $language->_('Missing a temporary folder'),
                    UPLOAD_ERR_CANT_WRITE => $language->_('Failed to write file to disk.'),
                    UPLOAD_ERR_EXTENSION  => $language->_('A PHP extension stopped the file upload.'),
                ];
            }

            return $array[$code];
        }

    }

}

