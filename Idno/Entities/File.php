<?php

/**
 * Helpers for stored files: saving an upload to the site's file store, making thumbnails, checking that a file is
 * safe to serve, and finding a file again from its id or address.
 *
 * It is not an entity. The bytes and the lookup belong to the file store (Idno\Files\FileSystem); what
 * getByID() returns is an Idno\Files\File. The methods that read properties of `$this` (getMimeType(), getURL(),
 * passThroughBytes()) are left from an earlier design and have nothing to read here.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Entities {

    class File
    {

        /**
         * Writes data to a new temporary file in the site's temp folder. The caller deletes the file when done.
         *
         * @param  string $data The bytes to write
         * @return string|false The path of the new file, or false when no temporary file could be made
         */
        public static function writeTmpFile($data)
        {
            $tmpname = tempnam(\Idno\Core\Idno::site()->config()->getTempDir(), 'known');

            if ($tmpname) {
                file_put_contents($tmpname, $data);

                return $tmpname;
            }

            return false;
        }

        /**
         * Given a path to a JPEG, PNG or GIF on disk, makes a smaller copy, stores it in the file store and returns where it is.
         * A JPEG that records a rotation is turned the right way up first.
         *
         * Nothing is made when the image is already no larger than `$max_dimension` on both sides, or is of another type.
         *
         * @param string $file_path     Path to the file.
         * @param string $filename      Filename that the thumbnail should have on download (the extension is added).
         * @param int    $max_dimension The maximum number of pixels the thumbnail image should be along its longest side.
         * @param bool   $square        If this is set to true, the thumbnail will be made square by cropping the centre.
         * @return string|false The stored thumbnail's id followed by `/thumb.<ext>`. False when the file is not an image
         *                      at all. An image that is small enough, or of an unsupported type, gives false
         *                      for the thumbnail too (the function then returns the unset thumbnail value, false).
         */
        public static function createThumbnailFromFile($file_path, $filename, $max_dimension = 800, $square = false)
        {

            $thumbnail = false;

            // Rotate image where appropriate
            if (is_callable('exif_read_data')) {
                try {
                    if ($exif = exif_read_data($file_path)) {
                        if (!empty($exif['Orientation'])) {
                            $orientation = $exif['Orientation'];
                        }
                    }
                } catch (\Exception $e) {
                }
            }

            if ($photo_information = getimagesize($file_path)) {
                if ($photo_information[0] > $max_dimension || $photo_information[1] > $max_dimension) {
                    switch ($photo_information['mime']) {
                        case 'image/jpeg':
                            $image = imagecreatefromjpeg($file_path);
                            break;
                        case 'image/png':
                            if ($image = imagecreatefrompng($file_path)) {
                                $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
                                imagecolortransparent($image, $background);
                            }
                            break;
                        case 'image/gif':
                            if ($image = imagecreatefromgif($file_path)) {
                                $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
                                imagecolortransparent($image, $background);
                            }
                            break;
                    }
                    if (!empty($image)) {
                        if (isset($orientation)) {
                            switch ($orientation) {
                                case 8:
                                    $image = imagerotate($image, 90, 0);
                                    break;
                                case 3:
                                    $image = imagerotate($image, 180, 0);
                                    break;
                                case 6:
                                    $image = imagerotate($image, -90, 0);
                                    break;
                            }
                        }
                        $existing_width = imagesx($image);
                        $existing_height = imagesy($image);
                        if ($existing_width > $existing_height) {
                            $width = $max_dimension;
                            $height = round($existing_height * ($max_dimension / $existing_width));
                        } else {
                            $height = $max_dimension;
                            $width = round($existing_width * ($max_dimension / $existing_height));
                        }
                        if ($square) {
                            if ($width > $height) {
                                $new_height = $max_dimension;
                                $new_width = $max_dimension;
                                $original_height = $existing_height;
                                $original_width = $existing_height;
                                $offset_x = round(($existing_width - $existing_height) / 2);
                                $offset_y = 0;
                            } else {
                                $new_height = $max_dimension;
                                $new_width = $max_dimension;
                                $original_height = $existing_width;
                                $original_width = $existing_width;
                                $offset_x = 0;
                                $offset_y = round(($existing_height - $existing_width) / 2);
                            }
                        } else {
                            $new_height = $height;
                            $new_width = $width;
                            $original_height = $existing_height;//$photo_information[1];
                            $original_width = $existing_width; //$photo_information[0];
                            $offset_x = 0;
                            $offset_y = 0;
                        }
                        $image_copy = imagecreatetruecolor($new_width, $new_height);
                        imagealphablending($image_copy, false);
                        imagesavealpha($image_copy, true);
                        imagecopyresampled($image_copy, $image, 0, 0, $offset_x, $offset_y, $new_width, $new_height, $original_width, $original_height);

                        $tmp_dir = dirname($file_path);
                        switch ($photo_information['mime']) {
                            case 'image/jpeg':
                                imagejpeg($image_copy, $tmp_dir . '/' . $filename . '.jpg', 85);
                                $thumbnail = \Idno\Entities\File::createFromFile($tmp_dir . '/' . $filename . '.jpg', "thumb_{$max_dimension}.jpg", 'image/jpeg') . '/thumb.jpg';
                                @unlink($tmp_dir . '/' . $filename . '.jpg');
                                break;
                            case 'image/png':
                                imagepng($image_copy, $tmp_dir . '/' . $filename . '.png');
                                $thumbnail = \Idno\Entities\File::createFromFile($tmp_dir . '/' . $filename . '.png', "thumb_{$max_dimension}.png", 'image/png') . '/thumb.png';
                                @unlink($tmp_dir . '/' . $filename . '.png');
                                break;
                            case 'image/gif':
                                imagegif($image_copy, $tmp_dir . '/' . $filename . '.gif');
                                $thumbnail = \Idno\Entities\File::createFromFile($tmp_dir . '/' . $filename . '.gif', "thumb_{$max_dimension}.gif", 'image/gif') . '/thumb.gif';
                                @unlink($tmp_dir . '/' . $filename . '.gif');
                                break;
                        }
                    }
                } else {

                }

                return $thumbnail;

            }

            return false;
        }

        /**
         * Saves a file from disk into the site's file store.
         *
         * For an image, the stored MIME type comes from the image itself rather than from the caller, and a missing
         * or wrong extension is corrected (`.jpg`, `.gif`, `.png`, `.svg` or `.webp`). With `$destroy_exif`, a JPEG is
         * rewritten without its EXIF data (turned the right way up first) in place, so the file at `$file_path` changes.
         *
         * @param string $file_path     Full local path to the file
         * @param string $filename      Filename to store
         * @param string $mime_type     MIME type associated with the file
         * @param bool   $return_object Return the stored file instead of its id (default false: the id)
         * @param bool   $destroy_exif  When true and the file is a JPEG, the EXIF data is removed.
         * @return mixed The file's id (or the file when `$return_object` is true). False when the path does not exist, the
         *               filename is empty, there is no file store, or the store could not save it.
         */
        public static function createFromFile($file_path, $filename, $mime_type = 'application/octet-stream', $return_object = false, $destroy_exif = false)
        {
            if (file_exists($file_path) && !empty($filename)) {
                if ($fs = \Idno\Core\Idno::site()->filesystem()) {
                    $file = new File();

                    // Get image filesize
                    if (self::isImage($file_path)) {
                        $photo_information = getimagesize($file_path);
                        if (!empty($photo_information[0]) && !empty($photo_information[1])) {
                            $metadata['width'] = $photo_information[0];
                            $metadata['height'] = $photo_information[1];
                        }
                    }

                    // Is this an image?
                    if (!empty($photo_information)) {

                        $extension = strtolower(substr($filename, strrpos($filename, '.') + 1));
                        switch ($photo_information['mime']) {
                            case 'image/jpeg':
                                $mime_type = 'image/jpeg'; // Hardcode file metadata
                                if (!in_array($extension, ['jpg','jpeg'])) $filename .= '.jpg';
                                break;
                            case 'image/gif':
                                $mime_type = 'image/gif'; // Hardcode file metadata
                                if ($extension != 'gif') $filename .= '.gif';
                                break;
                            case 'image/png':
                                $mime_type = 'image/png'; // Hardcode file metadata
                                if ($extension != 'png') $filename .= '.png';
                                break;
                            case 'image/svg+xml':
                                $mime_type = 'image/svg+xml'; // Hardcode file metadata
                                if ($extension != 'svg') $filename .= '.svg';
                                break;
                            case 'image/webp':
                                $mime_type = 'image/webp'; // Hardcode file metadata
                                if ($extension != 'webp') $filename .= '.webp';
                                break;
                        }

                        // Do we want to remove EXIF data?
                        if ($destroy_exif) {
                            $tmpfname = $file_path;
                            switch ($photo_information['mime']) {
                                case 'image/jpeg':
                                    $image = imagecreatefromjpeg($tmpfname);

                                    // Since we're stripping Exif, we need to manually adjust orientation of main image
                                    try {
                                        if (function_exists('exif_read_data')) {

                                            $exif = exif_read_data($tmpfname);
                                            if (!empty($exif['Orientation'])) {
                                                switch ($exif['Orientation']) {
                                                    case 8:
                                                        $image = imagerotate($image, 90, 0);
                                                        break;
                                                    case 3:
                                                        $image = imagerotate($image, 180, 0);
                                                        break;
                                                    case 6:
                                                        $image = imagerotate($image, -90, 0);
                                                        break;
                                                }
                                            }

                                            $metadata['width'] = imagesx($image);
                                            $metadata['height'] = imagesy($image);
                                        }

                                        imagejpeg($image, $tmpfname);
                                    } catch (\Exception $e) {
                                        \Idno\Core\Idno::site()->logging()->error($e->getMessage());
                                    }
                                    break;
                            }

                        }
                    }

                    $metadata = array(
                        'filename' => $filename,
                        'mime_type' => $mime_type
                    );

                    if ($id = $fs->storeFile($file_path, $metadata, $metadata)) {
                        if (!$return_object) {
                            return $id;
                        } else {
                            return self::getByID($id);
                        }
                    }
                }
            }

            return false;
        }

        /**
         * Determines whether a file is an image PHP can read the size of (so an SVG, which has no pixel size, is not).
         *
         * @param string $file_path The path to a file
         * @return bool
         */
        public static function isImage($file_path)
        {
            if (!empty($file_path)) {
                if ($photo_information = getimagesize($file_path)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Checks that an upload carries nothing that could run if the file were opened in a browser: script or PHP tags,
         * event-handler attributes (`onclick=`, `onerror=` and the like) and `javascript:` addresses, in the file's
         * contents or in its name. This catches code hidden in an image or SVG.
         *
         * @param  string $file_path The path to the file to read
         * @param  string $file_name Optionally, the name the file will be stored under, checked the same way
         * @return bool True when nothing suspect was found
         */
        public static function isFileFreeFromScriptTags($file_path, $file_name = '')
        {
            foreach ([$file_name, file_get_contents($file_path)] as $contents) {
                $contents = strtolower($contents);
                // Check for script tags and PHP tags
                if (stripos($contents, '<script') !== false || stripos($contents, '<?php') !== false) {
                    return false;
                }
                // Check for event handler attributes (XSS vectors in SVG/HTML)
                if (preg_match('/\bon(error|load|click|mouseover|mouseout|focus|blur|submit|change|input|keydown|keyup|keypress)\s*=/i', $contents)) {
                    return false;
                }
                // Check for javascript: URIs
                if (preg_match('/javascript\s*:/i', $contents)) {
                    return false;
                }
            }
            return true;
        }

        /**
         * Finds a stored file by its id.
         *
         * @param  string $id The file's id; anything but a non-empty string finds nothing
         * @return \Idno\Files\File|false The file, or false when it does not exist, there is no file store or the store failed (the failure is logged)
         */
        static function getByID($id)
        {
            if (!is_string($id) || $id === '') {
                return false;
            }
            if ($fs = \Idno\Core\Idno::site()->filesystem()) {
                try {
                    return $fs->findOne(array('_id' => \Idno\Core\Idno::site()->db()->processID($id)));
                } catch (\Exception $e) {
                    \Idno\Core\Idno::site()->logging()->error($e->getMessage());
                }
            }

            return false;
        }

        /**
         * Says whether an upload is an SVG, going by the extension of the name it was uploaded as. The contents are not looked at.
         *
         * @param  string $file_path          The path of the file (not used)
         * @param  string $original_file_path The name or path the file had when it was uploaded
         * @return bool
         */
        public static function isSVG($file_path, $original_file_path)
        {
            if (pathinfo($original_file_path, PATHINFO_EXTENSION) == 'svg') {
                return true; // TODO better SVG validation would be nice
            }

            return false;
        }

        /**
         * Finds a stored file by the id the file store gave it, with no processing of the id.
         *
         * @param  string $uuid
         * @return mixed The file, or false when there is no file store
         */
        static function getByUUID($uuid)
        {
            if ($fs = \Idno\Core\Idno::site()->filesystem()) {
                return $fs->findOne($uuid);
            }

            return false;
        }

        /**
         * Finds the stored file an address of this site points to (`https://example.com/file/<id>/name.jpg`).
         *
         * @param  string $url
         * @return \Idno\Files\File|false The file, or false when the address is not a file of this site (an external address included) or the file is gone
         */
        static function getByURL($url)
        {
            if (!is_string($url) || $url === '') {
                return false;
            }
            // a file is named by its own address (never by a published id), so an address that is no file's costs no lookup
            $named = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class)->resolve($url, false);

            return $named !== null && $named->kind === \Idno\Identity\ResolvedRecord::FILE ? self::getByID($named->id) : false;
        }

        /**
         * The MIME type recorded on the object, or `application/octet-stream` when it has none.
         *
         * @return string
         */
        function getMimeType()
        {
            $mime_type = $this->mime_type;
            if (!empty($mime_type)) {
                return $this->mime_type;
            }

            return 'application/octet-stream';
        }

        /**
         * The public address of the file, `<site>/file/<id>/<name>`, or an empty string when the object has no id.
         *
         * @return string
         */
        function getURL()
        {
            if (!empty($this->_id)) {
                return \Idno\Core\Idno::site()->config()->url . 'file/' . $this->_id . '/' . urlencode($this->filename);
            }

            return '';
        }

        /**
         * The same as delete().
         */
        function remove()
        {
            return $this->delete();
        }

        /**
         * Does nothing: deleting a stored file is not implemented here.
         */
        function delete()
        {
            // TODO deleting files would be good ...
        }

        /**
         * Prints the contents of this file.
         */
        function passThroughBytes()
        {
            echo $this->getBytes();
        }

    }

}

